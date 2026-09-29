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
 * Un tour de duels : un jeu, et les duels qui s'y enchaînent
 * (doc/02-base-de-donnees.md §4).
 *
 * Le jeu appartient au **tour** depuis MVP-13b (#99) : tout le monde joue au
 * même, chacun une fois. Et un jeu ne donne qu'**un** tour depuis MVP-13d
 * (#133) : c'est cette colonne qui dit qu'un jeu est consommé, et le desk ne
 * propose que ceux qu'aucun tour ne porte encore.
 *
 * Il n'est désigné que par son identifiant : `Games` est un autre module, et on
 * ne traverse pas une frontière par une clé étrangère (doc/01-architecture.md
 * §3.4).
 *
 * Le tour naît **publié** : le MVP n'a pas d'écran qui fabriquerait un tour
 * vide à remplir plus tard, il a un aperçu qu'on publie ou qu'on jette
 * (doc/03-flow-partie.md §4). Ce qui n'est pas publié n'existe pas en base.
 */
#[ORM\Entity(repositoryClass: RoundRepository::class)]
#[ORM\Table(name: 'duel_round')]
// L'unique du numéro est aussi la garde de course : deux publications
// simultanées calculent forcément le **même** numéro — le dernier posé plus un —
// donc l'une des deux le heurte.
#[ORM\UniqueConstraint(name: 'uniq_duel_round_numero', columns: ['phase_id', 'number'])]
// Un jeu, un tour (#133). La règle vit d'abord dans `UnplayedGames`, qui la dit
// au commissaire avec ses mots ; celui-ci est le filet, pour les deux
// publications que la lecture ne sépare pas.
#[ORM\UniqueConstraint(name: 'uniq_duel_round_jeu', columns: ['event_id', 'game_id'])]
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

    /** Le jeu du tour, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'game_id', type: UuidType::NAME)]
    private Uuid $gameId;

    #[ORM\Column(length: 16, enumType: RoundStatus::class)]
    private RoundStatus $status;

    /** @var Collection<int, Duel> */
    #[ORM\OneToMany(targetEntity: Duel::class, mappedBy: 'round', cascade: ['persist'])]
    private Collection $duels;

    #[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    public function __construct(Event $event, Phase $phase, int $number, Uuid $gameId, RoundStatus $status = RoundStatus::Pending)
    {
        if ($number < 1) {
            throw new InvalidRound(\sprintf('Un tour porte un numéro à partir de 1, pas %d.', $number));
        }

        $this->id = Uuid::v7();
        $this->event = $event;
        $this->phase = $phase;
        $this->number = $number;
        $this->gameId = $gameId;
        $this->status = $status;
        $this->duels = new ArrayCollection();

        if (RoundStatus::Published === $status) {
            $this->publishedAt = new \DateTimeImmutable();
        }
    }

    /** Le tour tel qu'on le crée en MVP : généré, relu, publié dans la foulée. */
    public static function published(Event $event, Phase $phase, int $number, Uuid $gameId): self
    {
        return new self($event, $phase, $number, $gameId, RoundStatus::Published);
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

    public function getGameId(): Uuid
    {
        return $this->gameId;
    }

    public function getStatus(): RoundStatus
    {
        return $this->status;
    }

    /**
     * Les duels dans leur ordre de passage — celui du classement, donc celui
     * que le desk a sous les yeux. Le tri est fait ici plutôt que par un
     * `OrderBy` Doctrine : une collection fraîchement construite, encore en
     * mémoire, doit sortir comme une collection relue.
     *
     * Un duel joker a sa position comme les autres : il passe. Les exempts
     * d'avant #123, eux, n'en ont pas, et ferment la liste.
     *
     * @return list<Duel>
     */
    public function getDuels(): array
    {
        $duels = $this->duels->toArray();

        \usort($duels, static fn (Duel $a, Duel $b): int => [$a->getPosition() ?? \PHP_INT_MAX, $a->getId()->toRfc4122()]
            <=> [$b->getPosition() ?? \PHP_INT_MAX, $b->getId()->toRfc4122()]);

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

    /**
     * Plus rien à jouer : chaque duel est réglé ou annulé.
     *
     * Le duel joker n'y fait plus exception : il se saisit comme un autre
     * depuis #135, donc il retient la clôture du tour tant qu'il n'a pas son
     * vainqueur — et la clôture de la phase l'emporte comme les autres s'il
     * reste en suspens.
     */
    public function isOver(): bool
    {
        foreach ($this->duels as $duel) {
            if (!\in_array($duel->getStatus(), [DuelStatus::Settled, DuelStatus::Cancelled], true)) {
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
