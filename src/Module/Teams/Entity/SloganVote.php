<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\SloganBallot;
use App\Module\Teams\Repository\SloganVoteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne d'un bulletin du vote du slogan (#280) : un votant donne une
 * place (1, 2 ou 3) au slogan d'une équipe. Un bulletin se réécrit en entier
 * tant que la phase est ouverte.
 */
#[ORM\Entity(repositoryClass: SloganVoteRepository::class)]
#[ORM\Table(name: 'team_slogan_vote')]
#[ORM\UniqueConstraint(name: 'uniq_team_slogan_vote_rank', columns: ['phase_id', 'voter_id', 'rank'])]
#[ORM\UniqueConstraint(name: 'uniq_team_slogan_vote_team', columns: ['phase_id', 'voter_id', 'team_id'])]
class SloganVote
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Phase::class)]
    #[ORM\JoinColumn(name: 'phase_id', nullable: false, onDelete: 'CASCADE')]
    private Phase $phase;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'voter_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $voter;

    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
    private Team $team;

    #[ORM\Column(name: 'rank', type: Types::SMALLINT)]
    private int $rank;

    #[ORM\Column(name: 'cast_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $castAt;

    public function __construct(Phase $phase, Participant $voter, Team $team, int $rank)
    {
        if ($rank < 1 || $rank > \count(SloganBallot::SCALE)) {
            throw new \InvalidArgumentException(\sprintf('Une place du bulletin va de 1 à %d, pas %d.', \count(SloganBallot::SCALE), $rank));
        }

        $this->id = Uuid::v7();
        $this->event = $phase->getEvent();
        $this->phase = $phase;
        $this->voter = $voter;
        $this->team = $team;
        $this->rank = $rank;
        $this->castAt = new \DateTimeImmutable();
    }

    public function getTeam(): Team
    {
        return $this->team;
    }

    public function getRank(): int
    {
        return $this->rank;
    }
}
