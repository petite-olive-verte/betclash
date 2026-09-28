<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Event\MarketVoided;
use App\Module\Betting\Repository\BetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Annuler un marché et rendre les mises : égalité, forfait, blessure, duel
 * rejoué (doc/06-paris-et-cotes.md §7). Chaque mise encore posée repart au
 * complet, par une écriture `bet_refund` — rien n'est retiré du livre.
 *
 * Depuis `settled`, c'est l'**annulation après coup** — le match arrangé
 * découvert au dépouillement (MVP-26) : chaque gain versé est repris par une
 * écriture `payout_clawback`, puis chaque mise encore en cagnotte au règlement
 * est rendue. Le solde d'un joueur qui a déjà remisé son gain peut passer
 * négatif le temps que la salle s'en remette ; §7 l'accepte, et un solde
 * négatif bloque déjà les mises.
 *
 * Le chemin n'est ouvert que depuis la console : `Duel::cancel()` refuse un
 * duel réglé au desk, et c'est là que la garde vit (doc/13-tickets.md §1).
 */
final readonly class VoidMarket
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetRepository $bets,
        private Ledger $ledger,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Market $market, string $reason): void
    {
        if (MarketStatus::Voided === $market->getStatus()) {
            return;
        }

        $afterSettlement = MarketStatus::Settled === $market->getStatus();

        $rendered = $this->entityManager->wrapInTransaction(
            function () use ($market, $reason, $afterSettlement): int {
                $market->void($reason);
                $rendered = 0;

                // Tout tient dans **une** transaction : la reprise du gain et
                // le remboursement qui la suit sont un seul geste, et une
                // commande relancée retrouve le marché déjà `voided`, donc
                // sort plus haut sans rien réécrire.
                foreach ($this->bets->actives($market) as $bet) {
                    $this->refund($bet, $market->getVoidReason() ?? $reason);
                    $rendered += $bet->getAmount();
                }

                if ($afterSettlement) {
                    foreach ($this->bets->settled($market) as $bet) {
                        $this->clawBack($bet, $market->getVoidReason() ?? $reason);
                        $bet->reimburse();
                        $this->credit($bet, $market->getVoidReason() ?? $reason);
                        $rendered += $bet->getAmount();
                    }
                }

                $this->entityManager->flush();

                return $rendered;
            },
        );

        $this->bus->dispatch(new MarketVoided(
            $market->getId(),
            $market->getEvent()->getId(),
            $market->getVoidReason() ?? $reason,
            $rendered,
        ));
    }

    private function refund(Bet $bet, string $reason): void
    {
        $bet->refund();
        $this->credit($bet, $reason);
    }

    /**
     * Le gain déjà versé repart. §7 le veut en `bet_payout` négatif ; l'entité
     * du livre refuse un montant contraire au signe de sa nature, et c'est la
     * nature qui bouge — une nature dont le signe varie rendrait toute somme
     * du livre ambiguë.
     */
    private function clawBack(Bet $bet, string $reason): void
    {
        $payout = $bet->getPayout();

        if (null === $payout || 0 === $payout) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $bet->getEvent(),
            $bet->getParticipant(),
            -$payout,
            LedgerKind::PayoutClawback,
            IdempotencyKey::payoutClawback($bet->getId()),
            \mb_substr(\sprintf('−%d · gain repris : %s', $payout, $reason), 0, 120),
            ReferenceType::Bet,
            $bet->getId(),
        ));
    }

    /** La mise rendue, entière. */
    private function credit(Bet $bet, string $reason): void
    {
        $this->ledger->append(new LedgerEntry(
            $bet->getEvent(),
            $bet->getParticipant(),
            $bet->getAmount(),
            LedgerKind::BetRefund,
            IdempotencyKey::refund($bet->getId()),
            \mb_substr(\sprintf('+%d · remboursé : %s', $bet->getAmount(), $reason), 0, 120),
            ReferenceType::Bet,
            $bet->getId(),
        ));
    }
}
