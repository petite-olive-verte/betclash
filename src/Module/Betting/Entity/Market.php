<?php

declare(strict_types=1);

namespace App\Module\Betting\Entity;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use App\Module\Betting\Domain\Exception\InvalidMarketTransition;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Entity\Event;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un pari ouvert sur un sujet — un duel, un match d'équipe — et ses camps
 * (doc/02-base-de-donnees.md §6, doc/06-paris-et-cotes.md §2).
 *
 * Le sujet est désigné par son seul identifiant : Betting n'a pas le droit
 * d'associer une entité de Duels ou de Teams (doc/01-architecture.md §3.4).
 *
 * La cagnotte n'est pas stockée. Elle se somme des mises actives et des
 * apports de la maison — c'est ce que fait `Service\MarketPools`. Ici ne vit
 * que la machine à états : ouvert, fermé, réglé, annulé.
 */
#[ORM\Entity(repositoryClass: MarketRepository::class)]
#[ORM\Table(name: 'bet_market')]
#[ORM\UniqueConstraint(name: 'uniq_bet_market_sujet', columns: ['subject_type', 'subject_id', 'kind'])]
#[ORM\Index(name: 'idx_bet_market_event_status', columns: ['event_id', 'status'])]
class Market
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(name: 'subject_type', length: 16, enumType: SubjectType::class)]
    private SubjectType $subjectType;

    /** Un duel ou un match d'équipe, sans clé étrangère : ce sont d'autres modules. */
    #[ORM\Column(name: 'subject_id', type: UuidType::NAME)]
    private Uuid $subjectId;

    #[ORM\Column(length: 16, enumType: MarketKind::class)]
    private MarketKind $kind;

    #[ORM\Column(length: 16, enumType: MarketStatus::class)]
    private MarketStatus $status = MarketStatus::Open;

    /**
     * Le plafond est **copié** de la configuration à l'ouverture : changer la
     * règle en cours de week-end ne doit pas déplacer le plafond d'un marché
     * déjà pris (doc/02-base-de-donnees.md §6).
     */
    #[ORM\Column(name: 'max_stake_ratio', type: Types::DECIMAL, precision: 4, scale: 3)]
    private string $maxStakeRatio;

    /** @var Collection<int, Outcome> */
    #[ORM\OneToMany(targetEntity: Outcome::class, mappedBy: 'market', cascade: ['persist'])]
    private Collection $outcomes;

    #[ORM\ManyToOne(targetEntity: Outcome::class)]
    #[ORM\JoinColumn(name: 'winning_outcome_id', nullable: true, onDelete: 'SET NULL')]
    private ?Outcome $winningOutcome = null;

    #[ORM\Column(name: 'void_reason', type: Types::TEXT, nullable: true)]
    private ?string $voidReason = null;

    #[ORM\Column(name: 'opened_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $openedAt;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(name: 'voided_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $voidedAt = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct(
        Event $event,
        SubjectType $subjectType,
        Uuid $subjectId,
        MarketKind $kind,
        float $maxStakeRatio,
    ) {
        if ($maxStakeRatio <= 0.0 || $maxStakeRatio > 1.0) {
            throw new InvalidMarket(\sprintf('Le plafond de mise est une part de la cagnotte, entre 0 exclu et 1 : %s.', $maxStakeRatio));
        }

        $this->id = Uuid::v7();
        $this->event = $event;
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
        $this->kind = $kind;
        $this->maxStakeRatio = \number_format($maxStakeRatio, 3, '.', '');
        $this->outcomes = new ArrayCollection();
        $this->openedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getSubjectType(): SubjectType
    {
        return $this->subjectType;
    }

    public function getSubjectId(): Uuid
    {
        return $this->subjectId;
    }

    public function getKind(): MarketKind
    {
        return $this->kind;
    }

    public function getStatus(): MarketStatus
    {
        return $this->status;
    }

    public function getMaxStakeRatio(): float
    {
        return (float) $this->maxStakeRatio;
    }

    /**
     * Les camps dans leur ordre d'affichage. Le tri est fait ici plutôt que par
     * un `OrderBy` Doctrine : une collection fraîchement construite, encore en
     * mémoire, doit sortir dans le même ordre qu'une collection relue.
     *
     * @return list<Outcome>
     */
    public function getOutcomes(): array
    {
        $outcomes = $this->outcomes->toArray();

        \usort($outcomes, static fn (Outcome $a, Outcome $b): int => $a->getPosition() <=> $b->getPosition());

        return $outcomes;
    }

    /** @internal appelé par `Outcome::__construct` */
    public function addOutcome(Outcome $outcome): void
    {
        if (!$this->outcomes->contains($outcome)) {
            $this->outcomes->add($outcome);
        }
    }

    public function contains(Outcome $outcome): bool
    {
        return $outcome->getMarket()->getId()->equals($this->id);
    }

    /**
     * Ce participant est-il un des camps ? La question se règle sans sortir de
     * Betting : le camp d'un duel porte l'identifiant de son joueur, et c'est
     * tout ce dont on a besoin (doc/01-architecture.md §3.4).
     *
     * Elle sert deux fois : à refuser la mise, et à griser les tuiles avant
     * même qu'on l'essaie (artboard « Joueur · Marché, mon duel »).
     *
     * L'interdiction sur le match de son équipe demande, elle, de connaître
     * les équipes : elle arrivera avec elles (MVP-21).
     */
    public function involves(Uuid $participantId): bool
    {
        foreach ($this->outcomes as $outcome) {
            if ($outcome->getRefParticipantId()?->equals($participantId) ?? false) {
                return true;
            }
        }

        return false;
    }

    public function getWinningOutcome(): ?Outcome
    {
        return $this->winningOutcome;
    }

    public function getVoidReason(): ?string
    {
        return $this->voidReason;
    }

    public function getOpenedAt(): \DateTimeImmutable
    {
        return $this->openedAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function getVoidedAt(): ?\DateTimeImmutable
    {
        return $this->voidedAt;
    }

    public function acceptsBets(): bool
    {
        return $this->status->acceptsBets();
    }

    /**
     * Le guichet admet-il une mise posée à cette heure ? Ouvert, il admet
     * tout ; fermé, il n'admet que ce qui est arrivé **jusqu'à** sa fermeture
     * (doc/06-paris-et-cotes.md §5).
     *
     * L'égalité passe, et ce n'est pas un détail : les deux horodatages sont
     * écrits à la seconde, donc une mise honnête posée deux cents
     * millisecondes avant la fermeture porte la même heure qu'elle. À cette
     * précision-là, la frontière doit pencher du côté qui ne dépossède
     * personne.
     *
     * Ce que ce guichet arbitre n'est pas la course entre la pose et la
     * fermeture — c'est le verrou qui la tient, chez `Service\PlaceBet` et
     * `Service\CloseMarket`. C'est un filet, tendu sous le règlement.
     */
    public function admits(\DateTimeImmutable $placedAt): bool
    {
        return null === $this->closedAt || $placedAt <= $this->closedAt;
    }

    /** Le coup d'envoi : la première manche fige les cotes. */
    public function close(): void
    {
        $this->closedAt = $this->transitionTo(MarketStatus::Closed);
    }

    public function settle(Outcome $winner): void
    {
        if (!$this->contains($winner)) {
            throw new InvalidMarket(\sprintf('Le camp « %s » n\'appartient pas à ce marché.', $winner->getLabel()));
        }

        $this->settledAt = $this->transitionTo(MarketStatus::Settled);
        $this->winningOutcome = $winner;
    }

    public function void(string $reason): void
    {
        $reason = \trim($reason);

        if ('' === $reason) {
            throw new InvalidMarket('Une annulation dit pourquoi : c\'est ce que lira le joueur remboursé.');
        }

        $this->voidedAt = $this->transitionTo(MarketStatus::Voided);
        $this->voidReason = $reason;
    }

    /** Refuse le saut d'état et rend l'heure du passage. */
    private function transitionTo(MarketStatus $target): \DateTimeImmutable
    {
        if (!$this->status->canGoTo($target)) {
            throw new InvalidMarketTransition(\sprintf('Un marché « %s » ne passe pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;

        return new \DateTimeImmutable();
    }
}
