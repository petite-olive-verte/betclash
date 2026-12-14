<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Teams\Contract\RankedSlogan;
use App\Module\Teams\Contract\SloganBallotBoard;
use App\Module\Teams\Contract\SloganVoteReaderInterface;
use App\Module\Teams\Contract\TeamSlogan;
use App\Module\Teams\Domain\SloganBallots;
use App\Module\Teams\Domain\SloganTally;
use App\Module\Teams\Domain\TalliedSlogan;
use App\Module\Teams\Entity\SloganVote;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\SloganVoteRepository;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;

/**
 * Le vote du slogan (#280, ADR-061), en lecture : ce qui est au scrutin, le
 * bulletin d'un votant, et le dépouillement. Le dépôt est `CastSloganVote`.
 *
 * Au scrutin, les slogans déposés ; un membre n'y trouve pas celui de son
 * équipe. Le résultat ne se lit qu'à la cérémonie (#281) : le mur ne montre
 * que les slogans et le nombre de votants.
 */
final readonly class SloganVoteBox implements SloganVoteReaderInterface
{
    public function __construct(
        private SloganVoteRepository $votes,
        private TeamRepository $teams,
        private TeamMemberRepository $members,
        private ParticipantRepository $participants,
    ) {
    }

    /** La phase du vote du slogan, quel que soit son état. */
    public function phaseOf(Event $event): ?Phase
    {
        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::SloganVote === $phase->getKind()) {
                return $phase;
            }
        }

        return null;
    }

    /** Le scrutin ouvert, s'il y en a un. */
    public function open(Event $event): ?Phase
    {
        $phase = $event->getActivePhase();

        return $phase instanceof Phase && PhaseKind::SloganVote === $phase->getKind() ? $phase : null;
    }

    /**
     * Les équipes dont ce votant peut classer le slogan : celles qui en ont
     * un, sauf la sienne.
     *
     * @return list<Team>
     */
    public function votableFor(Event $event, Participant $voter): array
    {
        $own = $this->members->of($event, $voter)?->getTeam()->getId();

        return \array_values(\array_filter(
            $this->teams->ofEvent($event),
            static fn (Team $team): bool => null !== $team->getSlogan() && (null === $own || !$team->getId()->equals($own)),
        ));
    }

    /**
     * Le bulletin de ce votant, de la première place à la troisième : des
     * identifiants d'équipe.
     *
     * @return list<string>
     */
    public function ballotOf(Phase $phase, Participant $voter): array
    {
        return \array_map(
            static fn (SloganVote $vote): string => $vote->getTeam()->getId()->toRfc4122(),
            $this->votes->ballotOf($phase, $voter),
        );
    }

    public function board(Event $event): ?SloganBallotBoard
    {
        $phase = $this->phaseOf($event);

        if (!$phase instanceof Phase) {
            return null;
        }

        // Le texte ne se découvre qu'à l'ouverture du vote (ADR-060) : avant,
        // la vue du mur choisie par le desk reste muette.
        $slogans = $event->slogansAreFrozen()
            ? \array_filter($this->teams->ofEvent($event), static fn (Team $team): bool => null !== $team->getSlogan())
            : [];

        return new SloganBallotBoard(
            \array_values(\array_map(
                static fn (Team $team): TeamSlogan => new TeamSlogan($team->getId()->toRfc4122(), $team->getName(), $team->getSeed(), $team->getSlogan()),
                $slogans,
            )),
            $this->votes->votersOf($phase),
            \count($this->participants->players($event)),
            $phase->isActive(),
            $event->slogansAreFrozen(),
        );
    }

    public function ranking(Event $event): array
    {
        $phase = $this->phaseOf($event);

        if (!$phase instanceof Phase || 0 === $this->votes->votersOf($phase)) {
            return [];
        }

        $ranks = $this->votes->ranksOfPhase($phase);
        $slogans = [];

        foreach ($this->teams->ofEvent($event) as $team) {
            $slogan = $team->getSlogan();

            if (null !== $slogan) {
                $slogans[] = new SloganBallots($team->getId()->toRfc4122(), $team->getName(), $team->getSeed(), $slogan, $ranks[$team->getId()->toRfc4122()] ?? []);
            }
        }

        return \array_map(
            static fn (TalliedSlogan $slogan): RankedSlogan => new RankedSlogan($slogan->teamId, $slogan->teamName, $slogan->seed, $slogan->slogan, $slogan->points, $slogan->rank),
            SloganTally::rank($slogans),
        );
    }
}
