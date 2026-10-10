<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Domain\Launch;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\UnplayedGames;
use App\Module\Games\Contract\CatalogueReaderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le desk du commissaire, réduit à ce que MVP-13 lui doit : la liste des
 * tours, le formulaire qui en compose un — sur le jeu qu'il choisit (#99), un
 * jeu par tour (#133) — et l'aperçu qu'il publie (artboard « Desk · Générer le
 * tour »).
 *
 * L'aperçu ne s'écrit pas en base : il vit dans la session du desk, entre le
 * geste qui le compose et celui qui le publie. Un tour qu'on n'a pas publié
 * ne laisse donc aucune ligne derrière lui — on régénère, on ne nettoie pas.
 *
 * Le reste de la direction — changer de phase, annuler un duel, un forfait —
 * arrive avec MVP-19.
 */
final class DeskRoundController extends DeskController
{
    private const string TEAM_ROUNDS = 'App\\Module\\Teams\\Controller\\DeskTeamRoundController::rounds';

    /** Les deux onglets de la section, par la valeur du format de jeu (#149). */
    private const string DUEL = 'duel';

    private const string TEAM = 'team';

    public function __construct(
        EventFinder $events,
        private readonly RoundRepository $rounds,
        private readonly GenerateRound $generateRound,
        private readonly PublishRound $publishRound,
        private readonly UnplayedGames $unplayedGames,
        private readonly CatalogueReaderInterface $catalogue,
    ) {
        parent::__construct($events);
    }

    #[Route('/e/{code}/desk', name: 'desk', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function rounds(string $code, Request $request): Response
    {
        return $this->onDesk($code, fn (Event $event): Response => self::TEAM === $this->part($request, $event)
            // L'onglet « Duel équipes » montre les tours d'équipes (#148,
            // #149). Teams les rend lui-même : Duels lui passe la main par le
            // nom de son contrôleur, sans rien importer de lui.
            ? $this->forward(self::TEAM_ROUNDS, ['code' => $code])
            : $this->page($request, $event));
    }

    #[Route('/e/{code}/desk/round', name: 'desk_round_generate', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function generate(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            // Pas de jeu dans le formulaire : c'est le premier de la liste que
            // le commissaire demande, celui que le formulaire proposait par
            // défaut. `UnplayedGames` porte ce contrat, et le refus qui va avec.
            $chosen = $request->getPayload()->getString('game');

            try {
                $preview = ($this->generateRound)($event, '' === $chosen ? null : $chosen);
            } catch (InvalidRound $refusal) {
                // Un refus d'apparier est une situation de salle — pas assez
                // de joueurs, catalogue épuisé, jeu déjà joué — pas un
                // incident : son message est écrit pour être montré tel quel.
                return $this->page($request, $event, $refusal->getMessage());
            }

            $request->getSession()->set($this->slot($event), $preview);

            return $this->redirectToRoute('desk_round_preview', ['code' => $event->getJoinCode()->value]);
        });
    }

    #[Route('/e/{code}/desk/round/preview', name: 'desk_round_preview', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function preview(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            // Un aperçu composé avant le lancement survivrait en session : le
            // montrer offrirait un « Publier » qui échouerait (#96). La liste
            // des tours, elle, dit ce qui manque.
            if (!$preview instanceof RoundPreview || !$event->isRunning()) {
                return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
            }

            return $this->render('desk/preview.html.twig', [
                'event' => $event,
                'preview' => $preview,
            ]);
        });
    }

    #[Route('/e/{code}/desk/round/publish', name: 'desk_round_publish', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function publish(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            if (!$preview instanceof RoundPreview) {
                return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->publishRound)($event, $preview);
            } catch (InvalidRound $refusal) {
                // Un aperçu refusé ne se publiera plus : un joueur est parti ou
                // arrivé depuis (#264), le jeu est pris, le tour existe déjà.
                // Le garder ne laisserait que « Reprendre l'aperçu », refusé à
                // nouveau ; on le jette, et la liste repropose « Générer ».
                $request->getSession()->remove($this->slot($event));

                return $this->page($request, $event, $refusal->getMessage());
            }

            // L'aperçu a fait son office : le tour est en base, il n'a plus
            // rien à dire — et le garder ferait republier au rechargement.
            $request->getSession()->remove($this->slot($event));

            return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * L'onglet ouvert : celui que l'adresse demande, sinon celui de la phase
     * en cours (#149).
     */
    private function part(Request $request, Event $event): string
    {
        $asked = $request->query->getString('part');

        if (\in_array($asked, [self::DUEL, self::TEAM], true)) {
            return $asked;
        }

        return $this->sundayHasBegun($event) ? self::TEAM : self::DUEL;
    }

    /**
     * La phase des matchs d'équipe a-t-elle été ouverte ? Active ou close, le
     * samedi est derrière : la section s'ouvre sur le dimanche.
     */
    private function sundayHasBegun(Event $event): bool
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::TeamMatches === $phase->getKind()) {
                return PhaseStatus::Pending !== $phase->getStatus();
            }
        }

        return false;
    }

    /**
     * La liste des tours, dans tous ses états, et les jeux qu'il reste à jouer :
     * un jeu donne un tour, donc cette liste est celle de ce qu'il reste à jouer
     * (#133). Un refus re-rend l'écran avec son message, en 422.
     */
    private function page(Request $request, Event $event, ?string $error = null): Response
    {
        return $this->render('desk/rounds.html.twig', [
            'event' => $event,
            'rounds' => $this->rounds->of($event),
            // Le nom du jeu de chaque tour déjà joué : la liste des tours le
            // dit, comme celle du dimanche (#166).
            'games' => $this->gameNames($event),
            'unplayed' => $this->unplayedGames->of($event),
            // Ce qui empêche de générer, dit avec les mots du refus : l'écran
            // ne réécrit pas de son côté ce que la garde sait déjà dire.
            'obstacle' => $this->obstacle($event),
            // Le chemin de sortie n'existe que pour une partie qu'on peut
            // encore lancer : une partie finie ne se relance pas, et le desk
            // ne doit pas montrer un bouton qui n'a plus d'objet (#96). La
            // distinction vient de `Launch`, comme la phrase.
            'launchable' => Launch::launchable($event->getStatus()),
            'preview' => $this->stored($request, $event),
            'part' => self::DUEL,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Ce qui empêche de générer un tour, dans l'ordre où le commissaire doit
     * l'apprendre.
     *
     * La partie non lancée passe avant le catalogue, et avant la reprise d'un
     * aperçu (MVP-19b, #96) : c'est la seule des trois situations qui explique
     * aussi pourquoi les deux autres n'ont pas de sens, et le catalogue se
     * remplit de toute façon avant le lancement (ADR-017). L'ordre inverse
     * enverrait ajouter un jeu alors que le vrai geste est de lancer.
     */
    private function obstacle(Event $event): ?string
    {
        return Launch::obstacle($event->getStatus(), GenerateRound::GESTURE)
            // Le dimanche, l'onglet « Duel 1v1 » relit le samedi sans offrir
            // un geste que la génération refuserait (#149).
            ?? GenerateRound::closedDuelsPhase($event)
            ?? $this->unplayedGames->obstacle($event);
    }

    private function stored(Request $request, Event $event): ?RoundPreview
    {
        $preview = $request->getSession()->get($this->slot($event));

        return $preview instanceof RoundPreview ? $preview : null;
    }

    /**
     * Un aperçu par partie : deux évènements ne se marchent pas dessus.
     *
     * Le nom porte sa version : un aperçu sérialisé avant #135 porte des duels
     * sans le camp qui tient le joker, et le relire laisserait cette propriété
     * non initialisée au visage du desk. Changer de nom le laisse mourir dans
     * la session — le commissaire régénère, et le tour suivant nomme son joker.
     */
    private function slot(Event $event): string
    {
        return 'duels.preview.jokerpariable.'.$event->getId()->toRfc4122();
    }

    /**
     * @return array<string, string> identifiant du jeu => son nom
     */
    private function gameNames(Event $event): array
    {
        $names = [];

        foreach ($this->catalogue->forDuels($event) as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }
}
