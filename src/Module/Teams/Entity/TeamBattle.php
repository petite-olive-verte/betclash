<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Repository\TeamBattleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une bataille : toutes les équipes dans une seule partie, sur un jeu au
 * dernier survivant (#278, ADR-059). La bataille des ballons de l'Olympiade
 * de Noël en est une.
 *
 * Elle naît de la publication d'un tour d'équipes sur un tel jeu, à la place
 * des matchs, et elle n'a ni camps ni marché. Le desk désigne le **survivant**,
 * le dernier joueur debout : son équipe gagne. Elle reprend les états d'un
 * match ; elle passe d'annoncée à réglée en un geste, par `Running`, comme un
 * match aux points.
 */
#[ORM\Entity(repositoryClass: TeamBattleRepository::class)]
#[ORM\Table(name: 'team_battle')]
#[ORM\Index(name: 'idx_team_battle_event_status', columns: ['event_id', 'status'])]
class TeamBattle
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

    #[ORM\OneToOne(targetEntity: TeamRound::class, inversedBy: 'battle')]
    #[ORM\JoinColumn(name: 'round_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private TeamRound $round;

    #[ORM\Column(name: 'game_id', type: UuidType::NAME)]
    private Uuid $gameId;

    #[ORM\Column(length: 16, enumType: TeamMatchStatus::class)]
    private TeamMatchStatus $status = TeamMatchStatus::Announced;

    /** Le dernier joueur debout, désigné au desk. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'survivor_id', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $survivor = null;

    /** L'équipe du survivant, figée au verdict : elle gagne la bataille. */
    #[ORM\ManyToOne(targetEntity: Team::class)]
    #[ORM\JoinColumn(name: 'winner_team_id', nullable: true, onDelete: 'SET NULL')]
    private ?Team $winner = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancel_reason', type: Types::TEXT, nullable: true)]
    private ?string $cancelReason = null;

    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\Version]
    private int $version = 1;

    public function __construct(TeamRound $round)
    {
        $this->id = Uuid::v7();
        $this->event = $round->getEvent();
        $this->phase = $round->getPhase();
        $this->round = $round;
        $this->gameId = $round->getGameId();

        $round->holdBattle($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getPhase(): Phase
    {
        return $this->phase;
    }

    public function getRound(): TeamRound
    {
        return $this->round;
    }

    public function getGameId(): Uuid
    {
        return $this->gameId;
    }

    public function getStatus(): TeamMatchStatus
    {
        return $this->status;
    }

    public function getSurvivor(): ?Participant
    {
        return $this->survivor;
    }

    public function getWinner(): ?Team
    {
        return $this->winner;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function getCancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function isPending(): bool
    {
        return \in_array($this->status, TeamMatchStatus::pending(), true);
    }

    /**
     * Le verdict : le desk désigne le dernier joueur debout, et son équipe
     * gagne. L'équipe est celle du joueur au moment du verdict.
     *
     * @throws InvalidTeamMatch une bataille déjà réglée ou annulée, une équipe d'une autre partie
     */
    public function designate(Participant $survivor, Team $team): void
    {
        if (!$this->isPending()) {
            throw new InvalidTeamMatch(\sprintf('Une bataille « %s » n\'a plus de survivant à désigner.', $this->status->label()));
        }

        if (!$team->getEvent()->getId()->equals($this->event->getId())) {
            throw new InvalidTeamMatch('Cette équipe n\'est pas de cette partie.');
        }

        $this->status = TeamMatchStatus::Settled;
        $this->settledAt = new \DateTimeImmutable();
        $this->survivor = $survivor;
        $this->winner = $team;
    }

    /** La phase se ferme sur une bataille qui n'a pas eu lieu. Le motif est public. */
    public function cancel(string $reason): void
    {
        if (!$this->isPending()) {
            throw new InvalidTeamMatch(\sprintf('Une bataille « %s » ne s\'annule plus.', $this->status->label()));
        }

        $this->status = TeamMatchStatus::Cancelled;
        $this->cancelledAt = new \DateTimeImmutable();
        $this->cancelReason = \mb_substr(\trim($reason), 0, 500);
    }
}
