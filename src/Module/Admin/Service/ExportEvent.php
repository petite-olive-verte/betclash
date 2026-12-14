<?php

declare(strict_types=1);

namespace App\Module\Admin\Service;

use App\Module\Admin\Entity\Penalty;
use App\Module\Admin\Repository\PenaltyRepository;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Leg;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Repository\VoteRepository;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMatchLeg;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Entity\TeamRound;
use App\Module\Teams\Repository\SloganVoteRepository;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use App\Module\Titles\Entity\Title;
use App\Module\Titles\Repository\TitleRepository;

/**
 * Une partie entière, à plat, pour l'archive (MVP-26, #27,
 * doc/03-flow-partie.md §9 — « archivage et re-simuler »).
 *
 * Ce n'est pas un `pg_dump` : celui de MVP-25 restaure un serveur, celui-ci
 * sort **une** partie, pseudos résolus, relisible sans Postgres. C'est
 * l'export qu'on garde après le week-end, pas celui qu'on restaure pendant.
 *
 * Il vit chez Admin parce qu'il traverse tous les modules, et qu'Admin est
 * celui à qui doc/01-architecture.md §3 confie « tout (journalisation) ».
 *
 * **Aucune session n'en sort**, ni cookie, ni rien qui permette de reprendre
 * l'identité d'un joueur : une archive qui circule ne doit pas rendre la
 * partie rejouable au sens propre (doc/10-securite.md).
 */
final readonly class ExportEvent
{
    public function __construct(
        private GameRepository $games,
        private RoundRepository $rounds,
        private MarketRepository $markets,
        private BetRepository $bets,
        private LedgerEntryRepository $ledger,
        private PenaltyRepository $penalties,
        private VoteRepository $votes,
        private TeamRepository $teams,
        private TeamMemberRepository $teamMembers,
        private TeamMatchRepository $teamMatches,
        private TeamBattleRepository $teamBattles,
        private SloganVoteRepository $sloganVotes,
        private TeamRoundRepository $teamRounds,
        private TitleRepository $titles,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Event $event): array
    {
        return [
            'exportedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'event' => $this->event($event),
            'config' => $this->configuration($event),
            'phases' => \array_map($this->phase(...), $event->getPhases()->toArray()),
            'participants' => \array_map($this->participant(...), $event->getParticipants()->toArray()),
            'games' => \array_map($this->game(...), $this->games->findBy(['event' => $event], ['id' => 'ASC'])),
            'rounds' => \array_map($this->round(...), $this->rounds->of($event)),
            'teams' => $this->teams($event),
            'teamRounds' => \array_map($this->teamRound(...), $this->teamRounds->of($event)),
            'teamMatches' => \array_map($this->teamMatch(...), $this->teamMatches->findBy(['event' => $event], ['number' => 'ASC'])),
            'teamBattles' => \array_map($this->teamBattle(...), $this->teamBattles->ofEvent($event)),
            'markets' => \array_map($this->market(...), $this->markets->findBy(['event' => $event], ['id' => 'ASC'])),
            'ledger' => \array_map($this->entry(...), $this->ledger->findBy(['event' => $event], ['id' => 'ASC'])),
            'penalties' => \array_map($this->penalty(...), $this->penalties->ofEvent($event)),
            'ballots' => $this->ballots($event),
            'sloganBallots' => $this->sloganBallots($event),
            'titles' => \array_map($this->title(...), $this->titles->ofEvent($event)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(Event $event): array
    {
        return [
            'id' => $event->getId()->toRfc4122(),
            'name' => $event->getName(),
            'edition' => $event->getEdition(),
            'slug' => $event->getSlug(),
            'joinCode' => $event->getJoinCode()->value,
            'status' => $event->getStatus()->value,
            'timezone' => $event->getTimezone(),
            'startsAt' => $event->getStartsAt()->format(\DATE_ATOM),
            'endsAt' => $event->getEndsAt()?->format(\DATE_ATOM),
        ];
    }

    /**
     * Les règles de la partie, celles qui expliquent les nombres du reste :
     * un barème lu autrement rejouerait un autre classement. Ce sont les
     * siennes, et non celles de `betclash.yaml` (#171).
     *
     * @return array<string, mixed>
     */
    private function configuration(Event $event): array
    {
        $rules = $event->getRules();

        return [
            'duels' => [
                'legsToWin' => $rules->duels->legsToWin,
                'points' => $rules->duels->points,
                'fixedMatchPenalty' => $rules->duels->fixedMatchPenalty,
            ],
            'betting' => [
                'startingTokens' => $rules->betting->startingTokens,
                'maxStakeRatio' => $rules->betting->maxStakeRatio,
                'houseSeed' => $rules->betting->houseSeed,
                'rewards' => [
                    'duelWon' => $rules->betting->rewards->duelWon,
                    'teamMatchWon' => $rules->betting->rewards->teamMatchWon,
                    'gameApproved' => $rules->betting->rewards->gameApproved,
                    'bestGame' => $rules->betting->rewards->bestGame,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function phase(Phase $phase): array
    {
        return [
            'id' => $phase->getId()->toRfc4122(),
            'position' => $phase->getPosition(),
            'kind' => $phase->getKind()->value,
            'label' => $phase->getLabel(),
            'status' => $phase->getStatus()->value,
            'startsAt' => $phase->getStartsAt()?->format(\DATE_ATOM),
            'settings' => $phase->getSettings(),
        ];
    }

    /**
     * Le participant, sans rien de ce qui le reconnecterait : ni session, ni
     * cookie, ni empreinte d'appareil.
     *
     * @return array<string, mixed>
     */
    private function participant(Participant $participant): array
    {
        return [
            'id' => $participant->getId()->toRfc4122(),
            'nickname' => $participant->getNickname(),
            'avatar' => $participant->getAvatar(),
            'role' => $participant->getRole()->value,
            'status' => $participant->getStatus()->value,
            'joinedAt' => $participant->getJoinedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function game(Game $game): array
    {
        return [
            'id' => $game->getId()->toRfc4122(),
            'name' => $game->getName(),
            'material' => $game->getMaterial(),
            'rules' => $game->getRules(),
            'winCondition' => $game->getWinCondition(),
            'format' => $game->getFormat()->value,
            'legDurationMin' => $game->getLegDurationMin(),
            'scoring' => $game->getScoring()->value,
            'opensBets' => $game->opensBets(),
            'status' => $game->getStatus()->value,
            'sponsor' => $game->getSponsor()?->getNickname(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function round(Round $round): array
    {
        return [
            'id' => $round->getId()->toRfc4122(),
            'number' => $round->getNumber(),
            'phase' => $round->getPhase()->getLabel(),
            'gameId' => $round->getGameId()->toRfc4122(),
            'status' => $round->getStatus()->value,
            'publishedAt' => $round->getPublishedAt()?->format(\DATE_ATOM),
            'duels' => \array_map($this->duel(...), $round->getDuels()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function duel(Duel $duel): array
    {
        return [
            'id' => $duel->getId()->toRfc4122(),
            'position' => $duel->getPosition(),
            'status' => $duel->getStatus()->value,
            'playerA' => $duel->getParticipantA()->getNickname(),
            'playerB' => $duel->getParticipantB()?->getNickname(),
            'winner' => $duel->getWinner()?->getNickname(),
            'scoreA' => $duel->getScoreA(),
            'scoreB' => $duel->getScoreB(),
            'pointsA' => $duel->getPointsA(),
            'pointsB' => $duel->getPointsB(),
            'cancelReason' => $duel->getCancelReason(),
            'replayed' => $duel->isReplayed(),
            'settledAt' => $duel->getSettledAt()?->format(\DATE_ATOM),
            'legs' => \array_map($this->leg(...), $duel->getLegs()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function leg(Leg $leg): array
    {
        return [
            'number' => $leg->getNumber(),
            'winner' => $leg->getWinner()->getNickname(),
            'scoreA' => $leg->getScoreA(),
            'scoreB' => $leg->getScoreB(),
            'recordedAt' => $leg->getRecordedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * Les équipes et leurs membres, lus d'un coup : une requête par équipe
     * ferait autant d'allers-retours que de capitaines.
     *
     * @return list<array<string, mixed>>
     */
    private function teams(Event $event): array
    {
        $members = $this->teamMembers->byTeam($event);

        return \array_map(
            fn (Team $team): array => $this->team($team, $members[$team->getId()->toRfc4122()] ?? []),
            $this->teams->findBy(['event' => $event], ['seed' => 'ASC']),
        );
    }

    /**
     * @param list<TeamMember> $members
     *
     * @return array<string, mixed>
     */
    private function team(Team $team, array $members): array
    {
        return [
            'id' => $team->getId()->toRfc4122(),
            'name' => $team->getName(),
            'seed' => $team->getSeed(),
            'captain' => $team->getCaptain()?->getNickname(),
            'points' => $team->getPoints(),
            'wins' => $team->getWins(),
            'losses' => $team->getLosses(),
            'slogan' => $team->getSlogan(),
            'sloganWrittenAt' => $team->getSloganWrittenAt()?->format(\DATE_ATOM),
            'members' => \array_map(
                static fn (TeamMember $member): string => $member->getParticipant()->getNickname(),
                $members,
            ),
        ];
    }

    /**
     * Un tour d'équipes (#148). Ses matchs sortent à plat, sous `teamMatches`,
     * et le nomment : un match du round robin d'avant n'a pas de tour.
     *
     * @return array<string, mixed>
     */
    private function teamRound(TeamRound $round): array
    {
        return [
            'id' => $round->getId()->toRfc4122(),
            'number' => $round->getNumber(),
            'phaseId' => $round->getPhase()->getId()->toRfc4122(),
            'gameId' => $round->getGameId()->toRfc4122(),
            'publishedAt' => $round->getPublishedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teamBattle(TeamBattle $battle): array
    {
        return [
            'id' => $battle->getId()->toRfc4122(),
            'roundId' => $battle->getRound()->getId()->toRfc4122(),
            'status' => $battle->getStatus()->value,
            'survivor' => $battle->getSurvivor()?->getNickname(),
            'winner' => $battle->getWinner()?->getName(),
            'cancelReason' => $battle->getCancelReason(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teamMatch(TeamMatch $match): array
    {
        return [
            'id' => $match->getId()->toRfc4122(),
            'roundId' => $match->getRound()?->getId()->toRfc4122(),
            'number' => $match->getNumber(),
            'relaxations' => $match->getRelaxations(),
            'status' => $match->getStatus()->value,
            'scoring' => $match->getScoring()->value,
            'teamA' => $match->getTeamA()->getName(),
            'teamB' => $match->getTeamB()->getName(),
            'winner' => $match->getWinner()?->getName(),
            'scoreA' => $match->getScoreA(),
            'scoreB' => $match->getScoreB(),
            'legs' => \array_map(
                static fn (TeamMatchLeg $leg): array => [
                    'number' => $leg->getNumber(),
                    'winner' => $leg->getWinner()->getName(),
                ],
                $match->getLegs(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function market(Market $market): array
    {
        return [
            'id' => $market->getId()->toRfc4122(),
            'subjectType' => $market->getSubjectType()->value,
            'subjectId' => $market->getSubjectId()->toRfc4122(),
            'kind' => $market->getKind()->value,
            'status' => $market->getStatus()->value,
            'voidReason' => $market->getVoidReason(),
            'outcomes' => \array_map(
                static fn (Outcome $outcome): array => [
                    'id' => $outcome->getId()->toRfc4122(),
                    'label' => $outcome->getLabel(),
                    'position' => $outcome->getPosition(),
                ],
                $market->getOutcomes(),
            ),
            'bets' => \array_map($this->bet(...), $this->bets->findBy(['market' => $market], ['id' => 'ASC'])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bet(Bet $bet): array
    {
        return [
            'id' => $bet->getId()->toRfc4122(),
            'bettor' => $bet->getParticipant()->getNickname(),
            'outcome' => $bet->getOutcome()->getLabel(),
            'amount' => $bet->getAmount(),
            'status' => $bet->getStatus()->value,
            'payout' => $bet->getPayout(),
            'oddsAtPlacement' => $bet->getOddsAtPlacement(),
            'placedAt' => $bet->getPlacedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(LedgerEntry $entry): array
    {
        return [
            'id' => $entry->getId()->toRfc4122(),
            'participant' => $entry->getParticipant()?->getNickname(),
            'amount' => $entry->getAmount(),
            'kind' => $entry->getKind()->value,
            'referenceType' => $entry->getReferenceType()?->value,
            'referenceId' => $entry->getReferenceId()?->toRfc4122(),
            'idempotencyKey' => $entry->getIdempotencyKey()->value,
            'memo' => $entry->getMemo(),
            'createdAt' => $entry->getCreatedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function penalty(Penalty $penalty): array
    {
        return [
            'id' => $penalty->getId()->toRfc4122(),
            'participant' => $penalty->getParticipant()->getNickname(),
            'points' => $penalty->getPoints(),
            'tokens' => $penalty->getTokens(),
            'reason' => $penalty->getReason(),
            'relatedDuelId' => $penalty->getRelatedDuelId()?->toRfc4122(),
            'appliedBy' => $penalty->getAppliedBy()->getNickname(),
            'appliedAt' => $penalty->getAppliedAt()->format(\DATE_ATOM),
        ];
    }

    /**
     * Le dépouillement de chaque scrutin, jeu par jeu — et non les bulletins
     * nominatifs : le vote est secret, l'archive n'a pas à dire qui a mis quoi
     * en premier.
     *
     * @return list<array{phase: string, ranks: array<string, list<int>>}>
     */
    private function ballots(Event $event): array
    {
        $ballots = [];

        foreach ($event->getPhases() as $phase) {
            $ranks = $this->votes->ranksOfPhase($phase);

            if ([] === $ranks) {
                continue;
            }

            $ballots[] = [
                'phase' => $phase->getLabel(),
                'ranks' => $ranks,
            ];
        }

        return $ballots;
    }

    /**
     * Le dépouillement du vote du slogan (#280), équipe par équipe, secret
     * comme celui des jeux : les places reçues, jamais qui les a données.
     *
     * @return list<array{phase: string, ranks: array<string, list<int>>}>
     */
    private function sloganBallots(Event $event): array
    {
        $ballots = [];

        foreach ($event->getPhases() as $phase) {
            $ranks = $this->sloganVotes->ranksOfPhase($phase);

            if ([] !== $ranks) {
                $ballots[] = ['phase' => $phase->getLabel(), 'ranks' => $ranks];
            }
        }

        return $ballots;
    }

    /**
     * @return array<string, mixed>
     */
    private function title(Title $title): array
    {
        return [
            'key' => $title->getKey()->value,
            'label' => $title->getLabel(),
            'position' => $title->getPosition(),
            'status' => $title->getStatus()->value,
            'winner' => $title->getWinnerParticipant()?->getNickname(),
            'winnerTeamId' => $title->getWinnerTeamId()?->toRfc4122(),
            'standings' => $title->getStandings(),
        ];
    }
}
