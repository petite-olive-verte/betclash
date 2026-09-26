<?php

declare(strict_types=1);

namespace App\Module\Games\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\AddGame;
use App\Module\Games\Service\ApproveGame;
use App\Module\Games\Service\CatalogueCapacity;
use App\Module\Games\Service\RetireGame;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Les jeux » du desk (MVP-23b, #98).
 *
 * MVP-23 prévoyait « commande console **ou** desk » (doc/13-tickets.md §1) ;
 * seule la commande avait été construite, et le jour J le commissaire n'a pas
 * de terminal. C'est ici qu'un ami arrivé avec un jeu sous le bras entre au
 * catalogue, et que son parrain touche ses 10 jetons.
 *
 * **Avant le lancement seulement.** Le catalogue est l'entrée de l'appariement
 * et la portée des scrutins : une fois la partie lancée il ne bouge plus sous
 * eux, et l'écran devient une liste. La règle vit dans `AddGame`, `ApproveGame`
 * et `RetireGame` — l'écran n'en montre que la conséquence, en retirant les
 * gestes qu'il ne peut plus offrir (doc/01-architecture.md §3.3 : un contrôleur
 * reçoit, valide la forme, délègue, affiche).
 *
 * Retirer est un statut, jamais une suppression, et se défait depuis la liste
 * des retirés — sans quoi `uniq_game_game_name` retiendrait le nom pour
 * toujours et le retrait serait un mur.
 */
final class DeskGamesController extends AbstractController
{
    use DeskPage;

    public function __construct(
        private readonly EventFinder $events,
        private readonly GameRepository $games,
        private readonly ParticipantRepository $participants,
        private readonly CatalogueCapacity $capacity,
        private readonly AddGame $add,
        private readonly ApproveGame $approve,
        private readonly RetireGame $retire,
    ) {
    }

    #[Route('/e/{code}/desk/games', name: 'desk_games', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function games(string $code): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/games/add', name: 'desk_games_add', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function add(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            /** @var array<string, string> $draft ce que le commissaire vient de taper */
            $draft = [];

            foreach (['name', 'material', 'rules', 'win', 'format', 'duration', 'sponsor'] as $field) {
                $draft[$field] = \trim($request->getPayload()->getString($field));
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                // Un jeton périmé est le refus le plus bête de tous : la page
                // est restée ouverte pendant qu'on discutait de la règle. On ne
                // reprend pas sa saisie par-dessus.
                return $this->page($event, 'Le formulaire a expiré. Recommence.', $draft);
            }

            try {
                ($this->add)($event, $draft);
            } catch (GameRefused $refusal) {
                // Un refus de catalogue est une situation de salle — un nom
                // déjà pris, une durée mal tapée — pas un incident : son
                // message est écrit pour être montré tel quel.
                return $this->page($event, $refusal->getMessage(), $draft);
            }

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/games/retire', name: 'desk_games_retire', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function retire(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->move(
            $event,
            $request,
            $this->retire,
        ));
    }

    #[Route('/e/{code}/desk/games/restore', name: 'desk_games_restore', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function restore(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->move(
            $event,
            $request,
            // La remise repasse par l'approbation, qui redispatche l'annonce.
            // Le parrain n'est pas repayé : la clé d'idempotence de la prime
            // porte l'identifiant du jeu, et la ligne n'a jamais disparu.
            $this->approve,
        ));
    }

    /**
     * Retirer et remettre ne diffèrent que par le service appelé : même jeton,
     * même façon de retrouver le jeu, même refus, même retour.
     *
     * @param callable(Game): void $then
     */
    private function move(Event $event, Request $request, callable $then): Response
    {
        if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
            return $this->page($event, 'Le formulaire a expiré. Recommence.');
        }

        $game = $this->withId($event, $request->getPayload()->getString('game'));

        if (!$game instanceof Game) {
            return $this->page($event, GameRefused::unknownGame()->getMessage());
        }

        try {
            $then($game);
        } catch (GameRefused $refusal) {
            return $this->page($event, $refusal->getMessage());
        }

        return $this->back($event);
    }

    private function withId(Event $event, string $id): ?Game
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        foreach ([...$this->games->catalogue($event), ...$this->games->retired($event)] as $game) {
            if ($game->getId()->toRfc4122() === $id) {
                return $game;
            }
        }

        return null;
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('desk_games', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * La page de l'onglet. Un refus la re-rend avec son message, en 422, garnie
     * de ce que le commissaire venait de taper : lui reprendre six champs pour
     * une durée mal écrite le punirait deux fois.
     *
     * @param ?array<string, string> $draft
     */
    private function page(Event $event, ?string $error = null, ?array $draft = null): Response
    {
        // Une seule écriture de la règle, la même que celle des services : la
        // partie est ouverte, ou l'écran n'offre plus de geste (ADR-017).
        $open = EventStatus::Open === $event->getStatus();

        return $this->render('desk/games.html.twig', [
            'event' => $event,
            'catalogue' => $this->games->catalogue($event),
            'retired' => $this->games->retired($event),
            // Le lobby : la liste des parrains possibles. Un spectateur peut
            // parrainer, donc elle ne se confond pas avec celle des joueurs.
            'lobby' => $this->participants->lobby($event),
            'open' => $open,
            'formats' => GameFormat::cases(),
            // Ce que doc/08-appariement-suisse.md §4 voulait prévenir au
            // lancement, montré là où c'est encore actionnable. Pas un refus :
            // l'appariement garde le sien, chiffré.
            'capacity' => $this->capacity->of($event),
            'draft' => $draft ?? [],
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
