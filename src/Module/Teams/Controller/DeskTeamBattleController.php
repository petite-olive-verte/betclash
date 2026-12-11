<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\DesignateSurvivor;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * La bataille au desk (#278) : les joueurs de toutes les équipes, et le
 * survivant qu'on désigne. Le choix mène par un `GET` à l'écran qui dit ce que
 * le verdict engage (ADR-034), et seule sa confirmation écrit.
 */
final class DeskTeamBattleController extends AbstractController
{
    use DeskPage;

    private const string UUID = '[0-9a-fA-F-]{36}';

    private const string PICK = 'Choisis le survivant parmi les joueurs des équipes.';

    public function __construct(
        private readonly EventFinder $events,
        private readonly TeamBattleRepository $battles,
        private readonly TeamRepository $teams,
        private readonly TeamMemberRepository $members,
        private readonly ParticipantRepository $participants,
        private readonly CatalogueReaderInterface $catalogue,
        private readonly DesignateSurvivor $designate,
        private readonly ProjectScreen $screen,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/e/{code}/desk/battles/{battleId}', name: 'desk_battle', requirements: ['code' => self::CODE, 'battleId' => self::UUID], methods: ['GET'])]
    public function sheet(string $code, string $battleId): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($battleId): Response {
            $battle = $this->battleOf($event, $battleId);

            return $battle instanceof TeamBattle ? $this->renderSheet($battle) : $this->backToList($event);
        });
    }

    #[Route('/e/{code}/desk/battles/{battleId}/survivor', name: 'desk_battle_confirm', requirements: ['code' => self::CODE, 'battleId' => self::UUID], methods: ['GET'])]
    public function confirm(string $code, string $battleId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($battleId, $request): Response {
            $battle = $this->battleOf($event, $battleId);

            if (!$battle instanceof TeamBattle) {
                return $this->backToList($event);
            }

            if (!$battle->isPending()) {
                return $this->backToSheet($event, $battle);
            }

            $survivor = $this->participantOf($event, $request->query->getString('survivor'));

            if (!$survivor instanceof Participant) {
                return $this->renderSheet($battle, self::PICK);
            }

            try {
                $team = $this->designate->teamOf($battle, $survivor);
            } catch (InvalidTeamMatch) {
                return $this->renderSheet($battle, self::PICK);
            }

            return $this->render('desk/battle-confirm.html.twig', [
                'event' => $event,
                'battle' => $battle,
                'survivor' => $survivor,
                'team' => $team,
                'points' => $event->getRules()->teams->pointsForAWin(),
                'reward' => $event->getRules()->betting->rewards->teamMatchWon,
                'game' => $this->gameName($event, $battle),
            ]);
        });
    }

    #[Route('/e/{code}/desk/battles/{battleId}/survivor', name: 'desk_battle_designate', requirements: ['code' => self::CODE, 'battleId' => self::UUID], methods: ['POST'])]
    public function designate(string $code, string $battleId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($battleId, $request): Response {
            $battle = $this->battleOf($event, $battleId);

            if (!$battle instanceof TeamBattle) {
                return $this->backToList($event);
            }

            $payload = $request->getPayload();

            if (!$this->isCsrfTokenValid('desk', $payload->getString('_csrf_token'))) {
                return $this->renderSheet($battle, 'Le formulaire a expiré. Recommence.');
            }

            // Deux téléphones au desk : le formulaire emporte la version qu'il a
            // affichée, et une version périmée mène à l'écran de conflit.
            if ($payload->getInt('version') !== $battle->getVersion()) {
                return $this->conflict($battle);
            }

            $survivor = $this->participantOf($event, $payload->getString('survivor'));
            $team = $payload->getString('team');

            if (!$survivor instanceof Participant || !Uuid::isValid($team)) {
                return $this->renderSheet($battle, self::PICK);
            }

            try {
                ($this->designate)($battle, $survivor, Uuid::fromString($team));
            } catch (InvalidTeamMatch $refusal) {
                return $this->renderSheet($battle, $refusal->getMessage());
            } catch (OptimisticLockException) {
                // Un double appui : l'autre l'a réglée entre la lecture et
                // l'écriture.
                $this->entityManager->clear();
                $fresh = $this->battleOf($event, $battleId);

                return $fresh instanceof TeamBattle ? $this->conflict($fresh) : $this->backToList($event);
            }

            return $this->backToSheet($event, $battle);
        });
    }

    /**
     * « Match suivant » : le verdict de la bataille rend le mur au match du
     * moment (ADR-030). Il ne touche que l'accroche à cette bataille.
     */
    #[Route('/e/{code}/desk/battles/{battleId}/next', name: 'desk_battle_next', requirements: ['code' => self::CODE, 'battleId' => self::UUID], methods: ['POST'])]
    public function next(string $code, string $battleId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($battleId, $request): Response {
            $battle = $this->battleOf($event, $battleId);

            if (!$battle instanceof TeamBattle) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->renderSheet($battle, 'Le formulaire a expiré. Recommence.');
            }

            $this->screen->releaseMatch($event, $battle->getId());

            return $this->backToList($event);
        });
    }

    /** La feuille de la bataille, en 422 avec son message quand un geste est refusé. */
    private function renderSheet(TeamBattle $battle, ?string $error = null): Response
    {
        $event = $battle->getEvent();
        $members = $this->members->byTeam($event);
        $rosters = [];

        foreach ($this->teams->ofEvent($event) as $team) {
            $rosters[] = ['team' => $team, 'members' => $members[$team->getId()->toRfc4122()] ?? []];
        }

        return $this->render('desk/battle.html.twig', [
            'event' => $event,
            'battle' => $battle,
            'rosters' => $rosters,
            'game' => $this->gameName($event, $battle),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function conflict(TeamBattle $battle): Response
    {
        return $this->render('desk/battle-conflict.html.twig', [
            'event' => $battle->getEvent(),
            'battle' => $battle,
            'game' => $this->gameName($battle->getEvent(), $battle),
        ], new Response(status: Response::HTTP_CONFLICT));
    }

    private function battleOf(Event $event, string $battleId): ?TeamBattle
    {
        if (!Uuid::isValid($battleId)) {
            return null;
        }

        $battle = $this->battles->find(Uuid::fromString($battleId));

        return $battle instanceof TeamBattle && $battle->getEvent()->getId()->equals($event->getId()) ? $battle : null;
    }

    private function participantOf(Event $event, string $participantId): ?Participant
    {
        if (!Uuid::isValid($participantId)) {
            return null;
        }

        $participant = $this->participants->find(Uuid::fromString($participantId));

        return $participant instanceof Participant && $participant->getEvent()->getId()->equals($event->getId()) ? $participant : null;
    }

    private function gameName(Event $event, TeamBattle $battle): ?string
    {
        foreach ($this->catalogue->forTeams($event) as $game) {
            if ($game->id->equals($battle->getGameId())) {
                return $game->name;
            }
        }

        return null;
    }

    private function backToList(Event $event): Response
    {
        return $this->redirectToRoute('desk_matches', ['code' => $event->getJoinCode()->value]);
    }

    private function backToSheet(Event $event, TeamBattle $battle): Response
    {
        return $this->redirectToRoute('desk_battle', [
            'code' => $event->getJoinCode()->value,
            'battleId' => $battle->getId()->toRfc4122(),
        ]);
    }
}
