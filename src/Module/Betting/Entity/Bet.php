<?php

declare(strict_types=1);

namespace App\Module\Betting\Entity;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\InvalidBet;
use App\Module\Betting\Domain\PlacedBet;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Des jetons posés par un participant sur un camp (doc/02-base-de-donnees.md
 * §6). Rien ne s'efface : une mise retirée garde sa ligne et son heure, comme
 * le livre de comptes garde son débit et son crédit.
 *
 * Un même participant peut avoir plusieurs mises sur un marché ; c'est leur
 * somme que le plafond de 20 % regarde (MVP-10).
 */
#[ORM\Entity(repositoryClass: BetRepository::class)]
#[ORM\Table(name: 'bet_bet')]
#[ORM\Index(name: 'idx_bet_bet_market_status', columns: ['market_id', 'status'])]
#[ORM\Index(name: 'idx_bet_bet_participant', columns: ['participant_id', 'event_id'])]
class Bet
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Market::class)]
    #[ORM\JoinColumn(name: 'market_id', nullable: false, onDelete: 'CASCADE')]
    private Market $market;

    #[ORM\ManyToOne(targetEntity: Outcome::class)]
    #[ORM\JoinColumn(name: 'outcome_id', nullable: false, onDelete: 'CASCADE')]
    private Outcome $outcome;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participant;

    #[ORM\Column]
    private int $amount;

    #[ORM\Column(length: 16, enumType: BetStatus::class)]
    private BetStatus $status = BetStatus::Active;

    /** Figé au règlement : le gain brut, mise comprise. */
    #[ORM\Column(nullable: true)]
    private ?int $payout = null;

    /**
     * **Indicatif seulement.** En mutuel, la cote qui paie est celle de la
     * fermeture ; celle-ci sert au feed et à l'historique du joueur.
     */
    #[ORM\Column(name: 'odds_at_placement', type: Types::DECIMAL, precision: 8, scale: 3)]
    private string $oddsAtPlacement;

    #[ORM\Column(name: 'placed_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $placedAt;

    #[ORM\Column(name: 'withdrawn_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $withdrawnAt = null;

    #[ORM\Column(name: 'settled_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    public function __construct(
        Outcome $outcome,
        Participant $participant,
        int $amount,
        float $oddsAtPlacement,
    ) {
        $market = $outcome->getMarket();

        if (!$market->acceptsBets()) {
            throw new InvalidBet(\sprintf('Le marché est « %s » : il n\'accepte plus de mise.', $market->getStatus()->value));
        }

        if ($amount <= 0) {
            throw new InvalidBet(\sprintf('Une mise porte sur au moins un jeton, pas %d.', $amount));
        }

        if (!$participant->getEvent()->getId()->equals($market->getEvent()->getId())) {
            throw new InvalidBet('On ne mise que dans sa propre partie.');
        }

        $this->id = Uuid::v7();
        $this->event = $market->getEvent();
        $this->market = $market;
        $this->outcome = $outcome;
        $this->participant = $participant;
        $this->amount = $amount;
        $this->oddsAtPlacement = \number_format($oddsAtPlacement, 3, '.', '');
        $this->placedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getMarket(): Market
    {
        return $this->market;
    }

    public function getOutcome(): Outcome
    {
        return $this->outcome;
    }

    public function getParticipant(): Participant
    {
        return $this->participant;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getStatus(): BetStatus
    {
        return $this->status;
    }

    public function getPayout(): ?int
    {
        return $this->payout;
    }

    public function getOddsAtPlacement(): float
    {
        return (float) $this->oddsAtPlacement;
    }

    public function getPlacedAt(): \DateTimeImmutable
    {
        return $this->placedAt;
    }

    public function getWithdrawnAt(): ?\DateTimeImmutable
    {
        return $this->withdrawnAt;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    /**
     * Cette mise pèse-t-elle dans la cagnotte du camp, donc dans la cote ?
     * Il y faut deux choses : qu'elle soit encore posée, et que le guichet
     * l'ait admise (doc/06-paris-et-cotes.md §5).
     *
     * Une mise arrivée après la fermeture n'est dans la cagnotte de personne :
     * elle ne déplace aucune cote, et le règlement la rend au lieu de la
     * régler (#130).
     */
    public function countsInPool(): bool
    {
        return $this->status->countsInPool() && $this->market->admits($this->placedAt);
    }

    /** Ce que le domaine pur manipule pour calculer les gains. */
    public function toPlacedBet(): PlacedBet
    {
        return new PlacedBet($this->id->toRfc4122(), $this->outcome->getId()->toRfc4122(), $this->amount);
    }

    /** Le joueur reprend ses jetons tant que le marché est ouvert. */
    public function withdraw(): void
    {
        $this->leavesPool(BetStatus::Withdrawn);
        $this->withdrawnAt = new \DateTimeImmutable();
    }

    public function win(int $payout): void
    {
        if ($payout < $this->amount) {
            throw new InvalidBet(\sprintf('Un gain couvre au moins sa mise : %d pour %d jetons misés.', $payout, $this->amount));
        }

        $this->leavesPool(BetStatus::Won);
        $this->payout = $payout;
        $this->settledAt = new \DateTimeImmutable();
    }

    public function lose(): void
    {
        $this->leavesPool(BetStatus::Lost);
        $this->payout = 0;
        $this->settledAt = new \DateTimeImmutable();
    }

    /** Le marché est annulé : la mise est rendue, entière. */
    public function refund(): void
    {
        $this->leavesPool(BetStatus::Refunded);
        $this->settledAt = new \DateTimeImmutable();
    }

    /**
     * L'annulation **après** règlement : la mise, gagnée ou perdue, est rendue
     * (doc/06-paris-et-cotes.md §7, MVP-26).
     *
     * C'est un geste distinct de `refund()`, et non un assouplissement de sa
     * garde : celle-ci empêche un règlement rejoué de repayer, et cette
     * raison-là vaut toujours. Ici le marché vient d'être annulé, et le gain
     * a été repris juste avant par une écriture de reprise.
     *
     * Une mise retirée avant le coup d'envoi n'est pas concernée : elle a
     * quitté la cagnotte de son plein gré et a déjà été recréditée.
     */
    public function reimburse(): void
    {
        if (!\in_array($this->status, [BetStatus::Won, BetStatus::Lost], true)) {
            throw new InvalidBet(\sprintf('Une mise « %s » n\'est pas à reprendre : seule une mise réglée se rend après coup.', $this->status->value));
        }

        $this->status = BetStatus::Refunded;
        $this->settledAt = new \DateTimeImmutable();
    }

    /**
     * Une mise ne sort de la cagnotte qu'une fois : c'est ce qui empêche un
     * règlement rejoué de recréditer un gain déjà versé.
     */
    private function leavesPool(BetStatus $target): void
    {
        if (BetStatus::Active !== $this->status) {
            throw new InvalidBet(\sprintf('Une mise « %s » ne devient pas « %s ».', $this->status->value, $target->value));
        }

        $this->status = $target;
    }
}
