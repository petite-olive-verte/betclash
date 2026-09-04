<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une manche d'un match d'équipe : quelle équipe l'a gagnée
 * (doc/02-base-de-donnees.md §5, « identique à `duel_leg` avec `match_id` »).
 *
 * `recorded_by` est le greffier qui a saisi : c'est tout l'audit que garde le
 * MVP (doc/13-tickets.md §1), et il suffit à savoir à qui demander quand un
 * score est contesté le lendemain.
 *
 * La manche est un fait, jamais retouché : le desk annule la dernière et en
 * saisit une autre.
 */
#[ORM\Entity]
#[ORM\Table(name: 'team_match_leg')]
#[ORM\UniqueConstraint(name: 'uniq_team_match_leg_numero', columns: ['match_id', 'number'])]
class TeamMatchLeg
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: TeamMatch::class, inversedBy: 'legs')]
    #[ORM\JoinColumn(name: 'match_id', nullable: false, onDelete: 'CASCADE')]
    private TeamMatch $match;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $number;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'winner_team_id', nullable: false, onDelete: 'CASCADE')]
    private Team $winner;

    /** Le greffier qui a appuyé sur le bouton. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'recorded_by', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $recordedBy;

    #[ORM\Column(name: 'recorded_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $recordedAt;

    public function __construct(TeamMatch $match, int $number, Team $winner, ?Participant $recordedBy = null)
    {
        $this->id = Uuid::v7();
        $this->match = $match;
        $this->number = $number;
        $this->winner = $winner;
        $this->recordedBy = $recordedBy;
        $this->recordedAt = new \DateTimeImmutable();
        $match->addLeg($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getMatch(): TeamMatch
    {
        return $this->match;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getWinner(): Team
    {
        return $this->winner;
    }

    public function getRecordedBy(): ?Participant
    {
        return $this->recordedBy;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
