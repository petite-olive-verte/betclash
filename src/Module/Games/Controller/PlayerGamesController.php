<?php

declare(strict_types=1);

namespace App\Module\Games\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\AddGame;
use App\Module\Games\Service\CatalogueWindow;
use App\Module\Games\Service\ProposeGame;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'onglet Jeux du téléphone (#191, artboard « Joueur · Jeux ») : le catalogue
 * retenu et les cinq contraintes.
 *
 * **« Proposer un jeu » est fermé pour le moment** (#237, décision de
 * l'organisateur du 2 octobre 2026) : c'est le desk qui ajoute les jeux, et
 * qui dit à qui ils sont (#231). Tout le chemin de la proposition reste là —
 * le formulaire, `ProposeGame`, la file du desk — derrière
 * le paramètre `games.player_proposals`, pour le rouvrir d'un interrupteur.
 *
 * Ouverte, la proposition attend le desk, qui la retient ou la refuse. Tant
 * qu'elle attend ou qu'elle est retenue, le joueur n'en propose pas d'autre :
 * un joueur n'amène qu'un jeu (#161).
 */
final class PlayerGamesController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** Les champs du formulaire, ceux du desk (#98) moins le parrain : c'est soi. */
    private const array FIELDS = ['name', 'material', 'rules', 'win', 'format', 'duration'];

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly GameRepository $games,
        private readonly CatalogueWindow $window,
        private readonly ProposeGame $propose,
        private readonly Subscription $subscription,
        #[Autowire(param: 'games.player_proposals')]
        private readonly bool $proposalsOpen,
    ) {
    }

    #[Route('/e/{code}/games', name: 'player_games', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->page($request, $event, $me));
    }

    #[Route('/e/{code}/games', name: 'player_games_propose', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function propose(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            // Fermé, un envoi forgé ne crée rien : il revient à l'onglet, qui
            // dit que le desk ajoute les jeux.
            if (!$this->proposalsOpen) {
                return $this->redirectToRoute('player_games', ['code' => $event->getJoinCode()->value]);
            }

            $draft = [];

            foreach (self::FIELDS as $field) {
                $draft[$field] = \trim($request->getPayload()->getString($field));
            }

            if (!$this->isCsrfTokenValid('games', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, $me, 'Le formulaire a expiré. Recommence.', $draft);
            }

            try {
                ($this->propose)($me, $draft);
            } catch (GameRefused $refusal) {
                // Les refus du catalogue sont écrits pour être montrés tels
                // quels : un nom déjà pris, une durée mal tapée.
                return $this->page($request, $event, $me, $refusal->getMessage(), $draft);
            }

            return $this->redirectToRoute('player_games', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * @param array<string, string> $draft
     */
    private function page(Request $request, Event $event, Participant $me, ?string $error = null, array $draft = []): Response
    {
        $proposal = $this->games->proposalOf($event, $me);
        $brought = $this->games->broughtBy($event, $me);
        // Les formats dans lesquels un jeu peut encore entrer : la même règle
        // que le desk (ADR-017, ADR-029).
        $formats = \array_values(\array_filter(
            GameFormat::cases(),
            fn (GameFormat $format): bool => $this->window->isOpenFor($event, $format),
        ));
        $holds = $brought instanceof Game
            || ($proposal instanceof Game && \in_array($proposal->getStatus(), [GameStatus::Proposed, GameStatus::Approved], true));

        return $this->render('player/games.html.twig', [
            'event' => $event,
            'catalogue' => $this->games->catalogue($event),
            // Mon jeu : celui que le desk m'a fait parrainer, sinon ma
            // dernière proposition, quel qu'en soit le sort.
            'mine' => $brought ?? $proposal,
            'formats' => $formats,
            // Le bouton n'existe que si la proposition peut passer : la partie
            // laisse les joueurs proposer, une fenêtre est ouverte, et je n'ai
            // pas déjà un jeu.
            'canPropose' => $this->proposalsOpen && AddGame::playersBringGames($event) && [] !== $formats && !$holds,
            'playersBring' => AddGame::playersBringGames($event),
            'draft' => $draft,
            'error' => $error,
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @param callable(Event, Participant): Response $then
     */
    private function onEvent(string $code, callable $then): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        return $then($event, $me);
    }
}
