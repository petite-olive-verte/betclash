<?php

declare(strict_types=1);

namespace App\Module\Duels\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Duels\Repository\RoundRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un tour de duels : les appariements d'une même vague
 * (doc/02-base-de-donnees.md §4).
 *
 * Le tour naît **publié** : le MVP n'a pas d'écran qui fabriquerait un tour
 * vide à remplir plus tard, il a un aperçu qu'on publie ou qu'on jette
 * (doc/03-flow-partie.md §4). Ce qui n'est pas publié n'existe pas en base.
 */
#[ORM\Entity(repositoryClass: RoundRepository::class)]
#[ORM\Table(name: 'duel_round')]
#[ORM\UniqueConstraint(name: 'uniq_duel_round_numero', columns: ['phase_id', 'number'])]
class Round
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

    #[ORM\Column(type: Types::SMALLINT)]
    private int $number;

    #[ORM\Column(length: 16, enumType: RoundStatus::class)]
    private RoundStatus $status;

    /** @var Collection<int, Duel> */
    #[ORM\OneToMany(targetEntity: Duel::class, mappedBy: 'round', cascade: ['persist'])]
    private Collection $duels;

    #[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    public function __construct(Event $event, Phase $phase, int $number, RoundStatus $status = RoundStatus::Pending)
    {
        if ($number < 1) {
            throw new InvalidRound(\sprintf('Un tour porte un numéro à partir de 1, pas %d.', $number));
        }

        $this->id = Uuid::v7();
        $this->event = $event;
        $this->phase = $phase;
        $this->number = $number;
        $this->status = $status;
        $this->duels = new ArrayCollection();

        if (RoundStatus::Published === $status) {
            $this->publishedAt = new \DateTimeImmutable();
        }
    }

    /** Le tour tel qu'on le crée en MVP : généré, relu, publié dans la foulée. */
    public static function published(Event $event, Phase $phase, int $number): self
    {
        return new self($event, $phase, $number, RoundStatus::Published);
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

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getStatus(): RoundStatus
    {
        return $this->status;
    }

    /**
     * Les duels dans l'ordre où l'appariement les a posés — celui du
     * classement, donc celui que le desk a sous les yeux. Le tri est fait ici
     * plutôt que par un `OrderBy` Doctrine : une collection fraîchement
     * construite, encore en mémoire, doit sortir comme une collection relue.
     *
     * L'identifiant suffit à l'obtenir : un UUID v7 porte l'heure de sa
     * création.
     *
     * @return list<Duel>
     */
    public function getDuels(): array
    {
        $duels = $this->duels->toArray();

        \usort($duels, static fn (Duel $a, Duel $b): int => $a->getId()->compare($b->getId()));

        return $duels;
    }

    /** @internal appelé par `Duel::__construct` */
    public function addDuel(Duel $duel): void
    {
        if (!$this->duels->contains($duel)) {
            $this->duels->add($duel);
        }
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function publish(): void
    {
        $this->publishedAt = $this->transitionTo(RoundStatus::Published);
    }

    /**
     * Le tour suit ses duels : la première manche saisie sur l'un d'eux le met
     * en route, et le dernier verdict le clôt (doc/03-flow-partie.md §4).
     *
     * Les deux gestes sont tolérants au rejeu — un tour déjà en cours reste en
     * cours — parce qu'ils sont appelés à chaque saisie, pas une seule fois.
     */
    public function follow(): void
    {
        if (RoundStatus::Published === $this->status) {
            $this->transitionTo(RoundStatus::Running);
        }

        if (RoundStatus::Closed === $this->status || !$this->isOver()) {
            return;
        }

        $this->closedAt = $this->transitionTo(RoundStatus::Closed);
    }

    /** Plus rien à jouer : chaque duel est réglé, annulé, ou était un exempt. */
    public function isOver(): bool
    {
        foreach ($this->duels as $duel) {
            if (!\in_array($duel->getStatus(), [DuelStatus::Settled, DuelStatus::Cancelled, DuelStatus::Bye], true)) {
                return false;
            }
        }

        return true;
    }

    /** Refuse le saut d'état et rend l'heure du passage. */
    private function transitionTo(RoundStatus $target): \DateTimeImmutable
    {
        if (!$this->status->canGoTo($target)) {
            throw new InvalidRound(\sprintf('Un tour « %s » ne passe pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;

        return new \DateTimeImmutable();
    }
}
