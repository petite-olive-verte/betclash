<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Domain\Launch;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\TeamRoundPreview;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\SundayPhase;
use App\Module\Teams\Service\UnplayedTeamGames;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les tours du dimanche, au desk du commissaire (#148) : choisir le jeu
 * d'équipe du tour, relire l'aperçu, publier.
 *
 * Des routes parallèles à celles de `Duels\Controller\DeskRoundController`, et
 * non les mêmes rendues génériques : Duels n'importe rien de Teams
 * (doc/01-architecture.md §3.4).
 *
 * La liste n'a pas d'adresse à elle. C'est la section Les tours, `/desk`, qui
 * la rend dès que la phase du dimanche a commencé : le menu du desk n'a pas
 * de section pour le dimanche, et le commissaire retrouve ses tours au même
 * endroit les deux jours.
 *
 * L'aperçu ne s'écrit pas en base. Il vit dans la session du desk, entre le
 * geste qui le compose et celui qui le publie.
 */
final class DeskTeamRoundController extends AbstractController
{
    use DeskPage;

    public function __construct(
        private readonly EventFinder $events,
        private readonly TeamRoundRepository $rounds,
        private readonly TeamRepository $teams,
        private readonly CatalogueReaderInterface $catalogue,
        private readonly SundayPhase $sunday,
        private readonly UnplayedTeamGames $unplayedGames,
        private readonly GenerateTeamRound $generateRound,
        private readonly PublishTeamRound $publishRound,
    ) {
    }

    /** Rendue par la section Les tours, qui lui passe la main le dimanche. */
    public function rounds(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->page($request, $event));
    }

    #[Route('/e/{code}/desk/team-round', name: 'desk_team_round_generate', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function generate(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            // Pas de jeu dans le formulaire : c'est le premier de la liste que
            // le commissaire demande, celui que le formulaire proposait.
            $chosen = $request->getPayload()->getString('game');

            try {
                $preview = ($this->generateRound)($event, '' === $chosen ? null : $chosen);
            } catch (InvalidTeamRound $refusal) {
                // Un refus est une situation de salle, pas un incident : son
                // message est écrit pour être montré tel quel.
                return $this->page($request, $event, $refusal->getMessage());
            }

            $request->getSession()->set($this->slot($event), $preview);

            return $this->redirectToRoute('desk_team_round_preview', ['code' => $event->getJoinCode()->value]);
        });
    }

    #[Route('/e/{code}/desk/team-round/preview', name: 'desk_team_round_preview', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function preview(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            // Un aperçu qui ne peut plus se publier n'offre pas de bouton
            // « Publier » qui échouerait. La liste dit ce qui manque.
            if (!$preview instanceof TeamRoundPreview || null !== $this->sunday->obstacle($event, PublishTeamRound::GESTURE)) {
                return $this->backToList($event);
            }

            return $this->render('desk/team-round-preview.html.twig', [
                'event' => $event,
                'preview' => $preview,
            ]);
        });
    }

    #[Route('/e/{code}/desk/team-round/publish', name: 'desk_team_round_publish', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function publish(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            $preview = $this->stored($request, $event);

            if (!$preview instanceof TeamRoundPreview) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->publishRound)($event, $preview);
            } catch (InvalidTeamRound $refusal) {
                // L'aperçu refusé ne se republiera pas mieux : le garder
                // cacherait le formulaire derrière « Reprendre l'aperçu ».
                $request->getSession()->remove($this->slot($event));

                return $this->page($request, $event, $refusal->getMessage());
            }

            // L'aperçu a fait son office, et le garder ferait republier au
            // rechargement.
            $request->getSession()->remove($this->slot($event));

            return $this->backToList($event);
        });
    }

    /**
     * Le commissaire change d'avis : l'aperçu quitte la session, et la liste
     * propose de nouveau le choix du jeu (récit 13). Rien n'était en base,
     * rien n'est à nettoyer.
     */
    #[Route('/e/{code}/desk/team-round/abandon', name: 'desk_team_round_abandon', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function abandon(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($request, $event, 'Le formulaire a expiré. Recommence.');
            }

            $request->getSession()->remove($this->slot($event));

            return $this->backToList($event);
        });
    }

    private function backToList(Event $event): Response
    {
        return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * La liste des tours d'équipes, et les jeux d'équipe qu'il reste à jouer.
     * Un refus re-rend l'écran avec son message, en 422.
     */
    private function page(Request $request, Event $event, ?string $error = null): Response
    {
        return $this->render('desk/team-rounds.html.twig', [
            'event' => $event,
            'rounds' => $this->rounds->of($event),
            'games' => $this->gameNames($event),
            'unplayed' => $this->unplayedGames->of($event),
            // Ce qui empêche de générer, dit avec les mots du refus.
            'obstacle' => $this->obstacle($event),
            'launchable' => Launch::launchable($event->getStatus()),
            'preview' => $this->stored($request, $event),
            'part' => 'team',
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Ce qui empêche de générer un tour d'équipes, dans l'ordre du refus de
     * `GenerateTeamRound` : la partie, la phase, le catalogue, les équipes.
     * L'écran annonce ce que le bouton rencontrerait.
     */
    private function obstacle(Event $event): ?string
    {
        $obstacle = $this->sunday->obstacle($event, GenerateTeamRound::GESTURE)
            ?? $this->unplayedGames->obstacle($event);

        if (null !== $obstacle) {
            return $obstacle;
        }

        $teams = \count($this->teams->ofEvent($event));

        return $teams < 2 ? GenerateTeamRound::tooFewTeams($teams) : null;
    }

    /**
     * Le nom des jeux, par identifiant : Teams ne connaît du catalogue que ce
     * que Games lui en laisse lire (doc/01-architecture.md §3.4).
     *
     * @return array<string, string>
     */
    private function gameNames(Event $event): array
    {
        $names = [];

        foreach ($this->catalogue->forTeams($event) as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }

    private function stored(Request $request, Event $event): ?TeamRoundPreview
    {
        $preview = $request->getSession()->get($this->slot($event));

        return $preview instanceof TeamRoundPreview ? $preview : null;
    }

    /** Un aperçu par partie : deux évènements ne se marchent pas dessus. */
    private function slot(Event $event): string
    {
        return 'teams.round-preview.'.$event->getId()->toRfc4122();
    }
}
