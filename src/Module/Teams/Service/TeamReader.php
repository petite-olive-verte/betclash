<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Teams\Contract\ComposedTeam;
use App\Module\Teams\Contract\TeamPlayer;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;

/**
 * Les équipes, aplaties pour sortir de Teams (MVP-20).
 *
 * Les membres se lisent par leur dépôt, en une requête pour toute l'édition :
 * `Team` ne porte pas de collection, qui se périmerait entre une affectation
 * et la repeinte du mur qui la suit.
 */
final readonly class TeamReader implements TeamReaderInterface
{
    public function __construct(
        private TeamRepository $teams,
        private TeamMemberRepository $members,
        private ParticipantRepository $participants,
    ) {
    }

    public function teams(Event $event): array
    {
        $grouped = $this->members->byTeam($event);

        return \array_map(
            fn (Team $team): ComposedTeam => new ComposedTeam(
                $team->getId()->toRfc4122(),
                $team->getName(),
                $team->getCaptainId(),
                $team->getSeed(),
                $this->membersOf($team, $grouped[$team->getId()->toRfc4122()] ?? []),
            ),
            $this->teams->ofEvent($event),
        );
    }

    public function unassigned(Event $event): array
    {
        $taken = $this->members->byParticipant($event);

        $free = \array_filter(
            $this->participants->players($event),
            static fn (Participant $player): bool => !isset($taken[$player->getId()->toRfc4122()]),
        );

        return \array_values(\array_map(
            static fn (Participant $player): TeamPlayer => new TeamPlayer(
                $player->getId()->toRfc4122(),
                $player->getNickname(),
                $player->getAvatar(),
                false,
            ),
            $free,
        ));
    }

    /**
     * Le capitaine d'abord, puis les autres par pseudo : c'est l'ordre de
     * l'artboard, et le mur n'a pas à trier lui-même.
     *
     * @param list<TeamMember> $members
     *
     * @return list<TeamPlayer>
     */
    private function membersOf(Team $team, array $members): array
    {
        $captainId = $team->getCaptainId();
        $players = [];

        foreach ($members as $member) {
            $players[] = $this->playerOf($member, $captainId);
        }

        \usort($players, static fn (TeamPlayer $a, TeamPlayer $b): int => [$b->captain, $a->nickname] <=> [$a->captain, $b->nickname]);

        return $players;
    }

    private function playerOf(TeamMember $member, string $captainId): TeamPlayer
    {
        $participant = $member->getParticipant();
        $id = $participant->getId()->toRfc4122();

        return new TeamPlayer($id, $participant->getNickname(), $participant->getAvatar(), $id === $captainId);
    }
}
