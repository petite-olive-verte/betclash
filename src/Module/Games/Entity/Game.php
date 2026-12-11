<?php

declare(strict_types=1);

namespace App\Module\Games\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Repository\GameRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une épreuve du catalogue : ce qu'on joue, avec quoi, et comment on gagne.
 *
 * Elle n'a plus de capacité en terrains : depuis MVP-13b (#99), un tour se joue
 * à **un** jeu et ses duels s'y enchaînent, donc un jeu porte un duel à la fois
 * et le compter n'apprenait plus rien.
 */
#[ORM\Entity(repositoryClass: GameRepository::class)]
#[ORM\Table(name: 'game_game')]
#[ORM\UniqueConstraint(name: 'uniq_game_game_name', columns: ['event_id', 'name'])]
class Game
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    /**
     * Null quand le jeu vient de l'organisateur et non d'un participant.
     */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'proposed_by', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $proposedBy;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'sponsor_id', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $sponsor = null;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(type: Types::TEXT)]
    private string $material;

    #[ORM\Column(type: Types::TEXT)]
    private string $rules;

    #[ORM\Column(name: 'win_condition', type: Types::TEXT)]
    private string $winCondition;

    #[ORM\Column(length: 8, enumType: GameFormat::class)]
    private GameFormat $format;

    #[ORM\Column(name: 'leg_duration_min', type: Types::SMALLINT)]
    private int $legDurationMin;

    /** Comment le jeu se gagne (#276) : manches gagnantes par défaut. */
    #[ORM\Column(length: 16, enumType: ScoringMode::class, options: ['default' => 'legs'])]
    private ScoringMode $scoring = ScoringMode::Legs;

    /** Si ses matchs ouvrent un marché (#276) : oui par défaut. */
    #[ORM\Column(name: 'opens_bets', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $opensBets = true;

    #[ORM\Column(length: 16, enumType: GameStatus::class)]
    private GameStatus $status = GameStatus::Proposed;

    #[ORM\Column(name: 'reviewed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    public function __construct(
        Event $event,
        string $name,
        string $material,
        string $rules,
        string $winCondition,
        GameFormat $format,
        int $legDurationMin,
        ?Participant $proposedBy = null,
    ) {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->name = $name;
        $this->material = $material;
        $this->rules = $rules;
        $this->winCondition = $winCondition;
        $this->format = $format;
        $this->legDurationMin = $legDurationMin;
        $this->proposedBy = $proposedBy;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMaterial(): string
    {
        return $this->material;
    }

    public function getRules(): string
    {
        return $this->rules;
    }

    public function getWinCondition(): string
    {
        return $this->winCondition;
    }

    public function getFormat(): GameFormat
    {
        return $this->format;
    }

    public function getScoring(): ScoringMode
    {
        return $this->scoring;
    }

    /** Ses matchs ouvrent-ils un marché ? Jamais au dernier survivant. */
    public function opensBets(): bool
    {
        return $this->opensBets;
    }

    /**
     * Régler comment le jeu se gagne, et s'il ouvre des paris (#276).
     *
     * Un jeu en 1v1 ne se joue qu'en manches gagnantes : les points et le
     * dernier survivant opposent des équipes. Le dernier survivant n'ouvre
     * jamais de paris, quoi qu'on demande : son marché n'aurait pas deux camps.
     *
     * @throws GameRefused un mode d'équipe sur un jeu en 1v1
     */
    public function configure(ScoringMode $scoring, bool $opensBets): void
    {
        if ($scoring->needsTeams() && GameFormat::Team !== $this->format) {
            throw GameRefused::scoringNeedsTeams($scoring, $this->format);
        }

        $this->scoring = $scoring;
        $this->opensBets = $opensBets && $scoring->allowsBets();
    }

    public function getLegDurationMin(): int
    {
        return $this->legDurationMin;
    }

    public function getStatus(): GameStatus
    {
        return $this->status;
    }

    public function getProposedBy(): ?Participant
    {
        return $this->proposedBy;
    }

    public function getSponsor(): ?Participant
    {
        return $this->sponsor;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    /**
     * Ce jeu est-il celui de ce participant ? C'est ce qui lui interdit de
     * voter pour lui (doc/10-securite.md §2). Un jeu de l'organisateur n'est à
     * personne : il n'a pas de parrain (doc/02-base-de-donnees.md §7).
     */
    public function isOwnedBy(Participant $participant): bool
    {
        return $this->sponsor?->getId()->equals($participant->getId()) ?? false;
    }

    /**
     * Retenu au catalogue : celui qui l'a proposé en devient le parrain — c'est
     * lui qui apporte le matériel et arbitre la règle le jour J.
     */
    public function approve(): void
    {
        $this->status = GameStatus::Approved;
        $this->sponsor = $this->proposedBy;
        $this->reviewedAt = new \DateTimeImmutable();
    }

    /**
     * Le jeu trouve son parrain après coup (#231) : saisi dans l'assistant
     * avant que personne n'ait rejoint la partie, il est associé au desk au
     * joueur qui l'apporte. Il entre aussi comme proposeur, pour qu'une
     * remise au catalogue lui rende son jeu — `approve()` recopie l'un dans
     * l'autre.
     */
    public function bringBy(Participant $sponsor): void
    {
        $this->proposedBy = $sponsor;
        $this->sponsor = $sponsor;
    }

    /**
     * Sorti du catalogue : ni apparié, ni soumis au vote (MVP-23b, #98).
     *
     * Un statut, jamais une suppression. La ligne porte la clé d'idempotence de
     * la prime déjà versée à son parrain — le livre est append-only, et rien ne
     * se reprend —, et `game_vote.game_id` la référence. Retirer se défait par
     * `approve()`, qui ne repaie pas.
     */
    public function retire(): void
    {
        $this->status = GameStatus::Retired;
        $this->reviewedAt = new \DateTimeImmutable();
    }

    public function reject(): void
    {
        $this->status = GameStatus::Rejected;
        $this->reviewedAt = new \DateTimeImmutable();
    }
}
