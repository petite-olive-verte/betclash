<?php

declare(strict_types=1);

namespace App\Module\Duels\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Repository\DuelRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Deux joueurs, un jeu, un terrain (doc/02-base-de-donnees.md §4).
 *
 * Le jeu n'est désigné que par son identifiant : `Games` est un autre module,
 * et on ne traverse pas une frontière par une clé étrangère
 * (doc/01-architecture.md §3.4). L'étiquette du terrain est celle que lit le
 * greffier ; le nom du jeu, l'écran le compose.
 *
 * Un **bye** est un duel comme un autre, sans adversaire ni jeu : le joueur
 * seul d'un effectif impair garde ainsi une ligne dans son tour, et l'écran
 * « ton duel » a quelque chose à lui dire.
 *
 * `legs_to_win` est **copié** de la configuration à l'annonce : le duel reste
 * juste même si l'édition change de format en cours de route.
 */
#[ORM\Entity(repositoryClass: DuelRepository::class)]
#[ORM\Table(name: 'duel_duel')]
#[ORM\Index(name: 'idx_duel_duel_round', columns: ['round_id'])]
#[ORM\Index(name: 'idx_duel_duel_event_status', columns: ['event_id', 'status'])]
class Duel
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Round::class, inversedBy: 'duels')]
    #[ORM\JoinColumn(name: 'round_id', nullable: false, onDelete: 'CASCADE')]
    private Round $round;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_a_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participantA;

    /** Null pour un bye : le joueur seul n'a pas d'adversaire. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_b_id', nullable: true, onDelete: 'CASCADE')]
    private ?Participant $participantB;

    /** Un jeu du catalogue, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'game_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $gameId;

    #[ORM\Column(name: 'table_label', length: 20, nullable: true)]
    private ?string $tableLabel;

    #[ORM\Column(length: 16, enumType: DuelStatus::class)]
    private DuelStatus $status;

    #[ORM\Column(name: 'legs_to_win', type: Types::SMALLINT)]
    private int $legsToWin;

    /** @var Collection<int, Leg> */
    #[ORM\OneToMany(targetEntity: Leg::class, mappedBy: 'duel', cascade: ['persist'])]
    private Collection $legs;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'winner_id', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $winner = null;

    #[ORM\Column(name: 'score_a', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreA = 0;

    #[ORM\Column(name: 'score_b', type: Types::SMALLINT, options: ['default' => 0])]
    private int $scoreB = 0;

    #[ORM\Column(name: 'points_a', type: Types::SMALLINT, options: ['default' => 0])]
    private int $pointsA = 0;

    #[ORM\Column(name: 'points_b', type: Types::SMALLINT, options: ['default' => 0])]
    private int $pointsB = 0;

    /**
     * Les contraintes que l'appariement a dû relâcher pour poser ce duel,
     * gardées telles que le commissaire les a lues avant de publier
     * (doc/08-appariement-suisse.md §4).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $relaxations;

    #[ORM\Column(name: 'started_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancel_reason', type: Types::TEXT, nullable: true)]
    private ?string $cancelReason = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    /**
     * @param list<string> $relaxations
     */
    private function __construct(
        Round $round,
        Participant $participantA,
        ?Participant $participantB,
        ?Uuid $gameId,
        ?string $tableLabel,
        DuelStatus $status,
        int $legsToWin,
        array $relaxations = [],
    ) {
        if (null !== $participantB && $participantA->getId()->equals($participantB->getId())) {
            throw new InvalidDuel('Un duel oppose deux joueurs, pas un joueur à lui-même.');
        }

        if ($legsToWin < 1) {
            throw new InvalidDuel(\sprintf('Un duel se gagne en au moins une manche, pas %d.', $legsToWin));
        }

        $this->id = Uuid::v7();
        $this->event = $round->getEvent();
        $this->round = $round;
        $this->participantA = $participantA;
        $this->participantB = $participantB;
        $this->gameId = $gameId;
        $this->tableLabel = $tableLabel;
        $this->status = $status;
        $this->legsToWin = $legsToWin;
        $this->relaxations = $relaxations;
        $this->legs = new ArrayCollection();
        $round->addDuel($this);
    }

    /**
     * Le duel tel que `PublishRound` le pose : annoncé, terrain attribué,
     * marché sur le point d'ouvrir.
     *
     * @param list<string> $relaxations
     */
    public static function announce(
        Round $round,
        Participant $participantA,
        Participant $participantB,
        Uuid $gameId,
        string $tableLabel,
        int $legsToWin,
        array $relaxations = [],
    ): self {
        return new self($round, $participantA, $participantB, $gameId, $tableLabel, DuelStatus::Announced, $legsToWin, $relaxations);
    }

    /** L'exempt d'un effectif impair : ni adversaire, ni jeu, ni marché. */
    public static function bye(Round $round, Participant $participant, int $legsToWin): self
    {
        return new self($round, $participant, null, null, null, DuelStatus::Bye, $legsToWin);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getRound(): Round
    {
        return $this->round;
    }

    public function getParticipantA(): Participant
    {
        return $this->participantA;
    }

    public function getParticipantB(): ?Participant
    {
        return $this->participantB;
    }

    public function getGameId(): ?Uuid
    {
        return $this->gameId;
    }

    public function getTableLabel(): ?string
    {
        return $this->tableLabel;
    }

    public function getStatus(): DuelStatus
    {
        return $this->status;
    }

    public function getLegsToWin(): int
    {
        return $this->legsToWin;
    }

    /**
     * Les manches dans leur ordre de saisie.
     *
     * @return list<Leg>
     */
    public function getLegs(): array
    {
        $legs = $this->legs->toArray();

        \usort($legs, static fn (Leg $a, Leg $b): int => $a->getNumber() <=> $b->getNumber());

        return $legs;
    }

    /** @internal appelé par `Leg::__construct` */
    public function addLeg(Leg $leg): void
    {
        if (!$this->legs->contains($leg)) {
            $this->legs->add($leg);
        }
    }

    public function getWinner(): ?Participant
    {
        return $this->winner;
    }

    public function getScoreA(): int
    {
        return $this->scoreA;
    }

    public function getScoreB(): int
    {
        return $this->scoreB;
    }

    public function getPointsA(): int
    {
        return $this->pointsA;
    }

    public function getPointsB(): int
    {
        return $this->pointsB;
    }

    /**
     * @return list<string>
     */
    public function getRelaxations(): array
    {
        return $this->relaxations;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getCancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function isBye(): bool
    {
        return DuelStatus::Bye === $this->status;
    }

    public function opposes(Participant $participant): bool
    {
        return $this->participantA->getId()->equals($participant->getId())
            || ($this->participantB?->getId()->equals($participant->getId()) ?? false);
    }
}
