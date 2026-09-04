<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Repository\TeamMemberRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un joueur dans une équipe (doc/02-base-de-donnees.md §5).
 *
 * « Un joueur, une équipe » : c'est `uniq_team_member_participant` qui le
 * tient, sur `(event_id, participant_id)`. La colonne `event_id` ne figure
 * pas dans la liste du §5, mais la contrainte que le même §5 réclame l'exige,
 * et l'invariant 2 du §1 la demande de toute table métier.
 *
 * Le `picked_at_round` du §5 n'est pas repris : c'est le numéro de tour du
 * draft, et doc/13-tickets.md §1 a coupé le draft en direct — le commissaire
 * saisit les équipes, il n'y a pas de tour de parole à horodater.
 */
#[ORM\Entity(repositoryClass: TeamMemberRepository::class)]
#[ORM\Table(name: 'team_member')]
#[ORM\UniqueConstraint(name: 'uniq_team_member_team', columns: ['team_id', 'participant_id'])]
#[ORM\UniqueConstraint(name: 'uniq_team_member_participant', columns: ['event_id', 'participant_id'])]
class TeamMember
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
    private Team $team;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participant;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Team $team, Participant $participant)
    {
        $this->id = Uuid::v7();
        $this->event = $team->getEvent();
        $this->team = $team;
        $this->participant = $participant;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTeam(): Team
    {
        return $this->team;
    }

    /** L'équipe, telle qu'un écran l'identifie — sans traverser l'entité. */
    public function getTeamId(): string
    {
        return $this->team->getId()->toRfc4122();
    }

    public function getParticipant(): Participant
    {
        return $this->participant;
    }
}
