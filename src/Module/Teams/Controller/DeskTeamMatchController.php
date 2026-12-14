<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Service\KickOffTeamMatch;
use App\Module\Teams\Service\OpenTeamMatchBets;
use App\Module\Teams\Service\RecordTeamMatchLeg;
use App\Module\Teams\Service\RecordTeamMatchPoints;
use App\Module\Teams\Service\UndoLastTeamMatchLeg;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le desk du greffier, côté dimanche : la liste des matchs d'équipe et
 * l'écran à deux gros boutons (MVP-21, artboard « Desk · Match d'équipe »).
 *
 * « Même écran greffier » que le samedi, au sens de la forme et du geste :
 * une manche pour l'une, une manche pour l'autre, la dernière qu'on reprend
 * quand on s'est trompé de bouton, et la manche décisive qui passe par une
 * confirmation — elle fige un classement, verse une prime à toute une équipe
 * et règle le marché de la salle.
 *
 * Ce sont des routes **parallèles** à celles des duels, et non les mêmes
 * rendues génériques : rendre `DeskScoringController`, `RecordLeg` et `Duel`
 * indifférents à ce qu'ils opposent toucherait le chemin de saisie du samedi,
 * qui marche, pour économiser deux cents lignes d'écran.
 *
 * Deux différences avec la liste des duels, et une seule raison à chacune :
 * les matchs se rangent par **numéro** et non par terrain — il n'y en a qu'un
 * à la fois, doc/02-base-de-donnees.md §5 ne donne pas de `table_label` au
 * match — et il n'y a pas d'écran « meilleur joueur », les paris annexes
 * étant coupés (doc/13-tickets.md §1).
 */
final class DeskTeamMatchController extends AbstractController
{
    use DeskPage;

    private const string UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly TeamMatchRepository $matches,
        private readonly ParticipantRepository $participants,
        private readonly CatalogueReaderInterface $catalogue,
        private readonly RecordTeamMatchLeg $recordLeg,
        private readonly RecordTeamMatchPoints $recordPoints,
        private readonly KickOffTeamMatch $kickOffMatch,
        private readonly OpenTeamMatchBets $openBets,
        private readonly UndoLastTeamMatchLeg $undoLastLeg,
        private readonly ProjectScreen $screen,
        private readonly TeamBattleRepository $battles,
    ) {
    }

    #[Route('/e/{code}/desk/matches', name: 'desk_matches', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function matches(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            $matches = $this->matches->ofEvent($event);
            $battles = $this->battles->ofEvent($event);
            $tab = $request->query->getString('tab', 'todo');

            return $this->render('desk/matches.html.twig', [
                'event' => $event,
                'tab' => \in_array($tab, ['todo', 'running', 'done'], true) ? $tab : 'todo',
                'matches' => $matches,
                'battles' => $battles,
                'counts' => $this->counts([...$matches, ...$battles]),
                'games' => $this->gameNames($event),
            ]);
        });
    }

    #[Route('/e/{code}/desk/matches/{matchId}', name: 'desk_match', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['GET'])]
    public function match(string $code, string $matchId): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId): Response {
            $match = $this->matchOf($event, $matchId);

            return $match instanceof TeamMatch ? $this->sheet($match) : $this->backToList($event);
        });
    }

    #[Route('/e/{code}/desk/matches/{matchId}/confirm/{teamId}', name: 'desk_match_confirm', requirements: ['code' => self::CODE, 'matchId' => self::UUID, 'teamId' => self::UUID], methods: ['GET'])]
    public function confirm(string $code, string $matchId, string $teamId): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $teamId): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            $winner = $this->campOf($match, $teamId);

            // Un match aux points n'a pas de manche décisive (#277).
            if (!$match->getScoring()->isDefault()) {
                return $this->backToSheet($event, $match);
            }

            // Plus décisive du tout : le match a bougé entre-temps, ou cette
            // équipe n'en est pas. On renvoie à la saisie plutôt que
            // d'annoncer un verdict qui ne se produirait pas.
            if (!$winner instanceof Team || !$match->wouldDecide($winner)) {
                return $this->backToSheet($event, $match);
            }

            $winnerIsA = $winner->getId()->equals($match->getTeamA()->getId());
            $winnerLegs = ($winnerIsA ? $match->getScoreA() : $match->getScoreB()) + 1;
            $loserLegs = $winnerIsA ? $match->getScoreB() : $match->getScoreA();

            return $this->render('desk/match-confirm.html.twig', [
                'event' => $event,
                'match' => $match,
                'winner' => $winner,
                'winnerLegs' => $winnerLegs,
                'loserLegs' => $loserLegs,
                'points' => $event->getRules()->teams->pointsFor($winnerLegs, $loserLegs),
                'reward' => $event->getRules()->betting->rewards->teamMatchWon,
                'game' => $this->gameNames($event)[$match->getGameId()->toRfc4122()] ?? null,
            ]);
        });
    }

    #[Route('/e/{code}/desk/matches/{matchId}/leg', name: 'desk_match_leg', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function leg(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.');
            }

            $winner = $this->campOf($match, $request->getPayload()->getString('winner'));

            if (!$winner instanceof Team) {
                return $this->sheet($match, 'Cette équipe ne joue pas ce match.');
            }

            // Deux greffiers sur le même match est le cas normal d'une
            // matinée : le formulaire emporte la version qu'il a affichée, et
            // une version périmée mène à l'écran de conflit plutôt qu'à une
            // manche de trop.
            if ($request->getPayload()->getInt('version') !== $match->getVersion()) {
                return $this->render('desk/match-conflict.html.twig', [
                    'event' => $event,
                    'match' => $match,
                ], new Response(status: Response::HTTP_CONFLICT));
            }

            try {
                ($this->recordLeg)($match, $winner, $this->greffier());
            } catch (InvalidTeamMatch $refusal) {
                return $this->sheet($match, $refusal->getMessage());
            }

            return $this->backToSheet($event, $match);
        });
    }

    /**
     * « Match suivant » : le greffier rend le mur à la file.
     *
     * Le jumeau de « Duel suivant », et pour la même raison : le verdict qu'on
     * vient de confirmer tient le mur — et, le dimanche, les téléphones avec
     * lui — jusqu'à cet appui (ADR-030). Il ne relâche que l'accroche qui
     * désigne ce match-ci, et il ne touche pas la vue.
     */
    #[Route('/e/{code}/desk/matches/{matchId}/next', name: 'desk_match_next', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function next(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.');
            }

            $this->screen->releaseMatch($event, $match->getId());

            return $this->backToList($event);
        });
    }

    /**
     * Le score d'un match aux points (#277), premier appui : un `GET` qui rend
     * l'écran disant ce que le verdict engage (ADR-034 : Turbo avale un `200`
     * rendu depuis un `POST`). À égalité sans départage, la feuille revient
     * avec la question et les totaux tapés. Rien ne s'écrit ici.
     */
    #[Route('/e/{code}/desk/matches/{matchId}/points', name: 'desk_match_points', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['GET'])]
    public function points(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$match->getScoring()->isOnPoints() || !\in_array($match->getStatus(), [TeamMatchStatus::Announced, TeamMatchStatus::Running], true)) {
                return $this->backToSheet($event, $match);
            }

            $typed = [$request->query->getString('score_a'), $request->query->getString('score_b')];
            [$scoreA, $scoreB] = [$this->total($typed[0]), $this->total($typed[1])];

            if (null === $scoreA || null === $scoreB) {
                return $this->sheet($match, \sprintf('Un total s\'écrit en chiffres, de 0 à %d.', TeamMatch::MAX_POINTS), $typed);
            }

            $tiebreak = $this->campOf($match, $request->query->getString('tiebreak'));
            $winner = $match->winnerOnPoints($scoreA, $scoreB, $tiebreak);

            if (!$winner instanceof Team) {
                return $this->sheet($match, \sprintf('Égalité %d–%d : quelle équipe a gagné le départage ?', $scoreA, $scoreB), $typed, tie: true);
            }

            return $this->render('desk/match-points-confirm.html.twig', [
                'event' => $event,
                'match' => $match,
                'winner' => $winner,
                'scoreA' => $scoreA,
                'scoreB' => $scoreB,
                'tiebreak' => $scoreA === $scoreB ? $winner : null,
                'points' => $event->getRules()->teams->pointsForAWin(),
                'reward' => $event->getRules()->betting->rewards->teamMatchWon,
                'game' => $this->gameNames($event)[$match->getGameId()->toRfc4122()] ?? null,
            ]);
        });
    }

    /** La confirmation du score : c'est elle qui écrit, règle et paie (#277). */
    #[Route('/e/{code}/desk/matches/{matchId}/points', name: 'desk_match_points_record', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function recordPoints(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            $payload = $request->getPayload();
            $typed = [$payload->getString('score_a'), $payload->getString('score_b')];

            if (!$this->isCsrfTokenValid('desk', $payload->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.', $typed);
            }

            if ($payload->getInt('version') !== $match->getVersion()) {
                return $this->render('desk/match-conflict.html.twig', [
                    'event' => $event,
                    'match' => $match,
                ], new Response(status: Response::HTTP_CONFLICT));
            }

            [$scoreA, $scoreB] = [$this->total($typed[0]), $this->total($typed[1])];

            if (null === $scoreA || null === $scoreB) {
                return $this->sheet($match, \sprintf('Un total s\'écrit en chiffres, de 0 à %d.', TeamMatch::MAX_POINTS), $typed);
            }

            try {
                ($this->recordPoints)($match, $scoreA, $scoreB, $this->campOf($match, $payload->getString('tiebreak')));
            } catch (InvalidTeamMatch $refusal) {
                return $this->sheet($match, $refusal->getMessage(), $typed);
            }

            return $this->backToSheet($event, $match);
        });
    }

    /**
     * Le moment des paris (#294) : le marché du match ouvre, le mur passe sur
     * lui et les téléphones reçoivent l'appel à parier.
     */
    #[Route('/e/{code}/desk/matches/{matchId}/open-bets', name: 'desk_match_open_bets', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function openBets(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->openBets)($match);
            } catch (InvalidTeamMatch $refusal) {
                return $this->sheet($match, $refusal->getMessage());
            }

            return $this->backToSheet($event, $match);
        });
    }

    /**
     * Le coup d'envoi (#277) : « Fermer les paris et lancer le match » (#294).
     * Le jeu commence, le guichet ferme. Un appui sans écran de validation.
     */
    #[Route('/e/{code}/desk/matches/{matchId}/kick-off', name: 'desk_match_kick_off', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function kickOff(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->kickOffMatch)($match);
            } catch (InvalidTeamMatch $refusal) {
                return $this->sheet($match, $refusal->getMessage());
            }

            return $this->backToSheet($event, $match);
        });
    }

    #[Route('/e/{code}/desk/matches/{matchId}/undo', name: 'desk_match_undo', requirements: ['code' => self::CODE, 'matchId' => self::UUID], methods: ['POST'])]
    public function undo(string $code, string $matchId, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($matchId, $request): Response {
            $match = $this->matchOf($event, $matchId);

            if (!$match instanceof TeamMatch) {
                return $this->backToList($event);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($match, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->undoLastLeg)($match);
            } catch (InvalidTeamMatch $refusal) {
                return $this->sheet($match, $refusal->getMessage());
            }

            return $this->backToSheet($event, $match);
        });
    }

    /**
     * L'écran de saisie d'un match. Un refus le re-rend avec son message, en
     * 422, et un match aux points garde les totaux tapés ; `tie` y pose la
     * question du départage.
     *
     * @param array{string, string} $totals
     */
    private function sheet(TeamMatch $match, ?string $error = null, array $totals = ['', ''], bool $tie = false): Response
    {
        $event = $match->getEvent();

        return $this->render('desk/match.html.twig', [
            'event' => $event,
            'match' => $match,
            'game' => $this->gameNames($event)[$match->getGameId()->toRfc4122()] ?? null,
            'error' => $error,
            'totals' => $totals,
            'tie' => $tie,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Un total tapé au desk : des chiffres, dans les bornes, ou rien. */
    private function total(string $typed): ?int
    {
        $typed = \trim($typed);

        if ('' === $typed || !\ctype_digit($typed) || \strlen($typed) > 4) {
            return null;
        }

        $total = (int) $typed;

        return $total <= TeamMatch::MAX_POINTS ? $total : null;
    }

    private function backToList(Event $event): Response
    {
        return $this->redirectToRoute('desk_matches', ['code' => $event->getJoinCode()->value]);
    }

    private function backToSheet(Event $event, TeamMatch $match): Response
    {
        return $this->redirectToRoute('desk_match', [
            'code' => $event->getJoinCode()->value,
            'matchId' => $match->getId()->toRfc4122(),
        ]);
    }

    /** Le match de cette partie, ou rien — un identifiant venu d'ailleurs n'ouvre rien. */
    private function matchOf(Event $event, string $matchId): ?TeamMatch
    {
        if (!Uuid::isValid($matchId)) {
            return null;
        }

        $match = $this->matches->find(Uuid::fromString($matchId));

        return $match instanceof TeamMatch && $match->getEvent()->getId()->equals($event->getId()) ? $match : null;
    }

    /** Le camp désigné par le formulaire, s'il est bien du match. */
    private function campOf(TeamMatch $match, string $teamId): ?Team
    {
        foreach ([$match->getTeamA(), $match->getTeamB()] as $team) {
            if ($team->getId()->toRfc4122() === $teamId) {
                return $team;
            }
        }

        return null;
    }

    /**
     * Combien de matchs dans chaque onglet : le greffier voit le reste à faire
     * avant même d'ouvrir la liste.
     *
     * @param list<TeamMatch|TeamBattle> $matches
     *
     * @return array{todo: int, running: int, done: int}
     */
    private function counts(array $matches): array
    {
        $counts = ['todo' => 0, 'running' => 0, 'done' => 0];

        foreach ($matches as $match) {
            ++$counts[match ($match->getStatus()) {
                TeamMatchStatus::Announced => 'todo',
                TeamMatchStatus::Running => 'running',
                default => 'done',
            }];
        }

        return $counts;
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

    /** Le greffier qui appuie, pour la trace de la manche. */
    private function greffier(): ?Participant
    {
        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        return $this->participants->find($identity->participantId);
    }
}
