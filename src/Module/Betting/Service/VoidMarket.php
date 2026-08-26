<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\Exception\InvalidMarket;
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
 * Depuis `open` ou `closed` seulement. L'annulation **après règlement**, qui
 * doit d'abord reprendre les gains versés, passe par la commande console du
 * commissaire (doc/13-tickets.md, MVP-09 et MVP-26) : c'est une manœuvre rare
 * et lourde, qu'on ne met pas à portée d'un bouton.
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

        if (MarketStatus::Settled === $market->getStatus()) {
            throw new InvalidMarket('Un marché déjà réglé s\'annule par la commande console : il faut d\'abord reprendre les gains versés.');
        }

        $rendu = $this->entityManager->wrapInTransaction(
            function () use ($market, $reason): int {
                $market->void($reason);
                $rendu = 0;

                foreach ($this->bets->actives($market) as $mise) {
                    $this->rembourse($mise, $market->getVoidReason() ?? $reason);
                    $rendu += $mise->getAmount();
                }

                $this->entityManager->flush();

                return $rendu;
            },
        );

        $this->bus->dispatch(new MarketVoided(
            $market->getId(),
            $market->getEvent()->getId(),
            $market->getVoidReason() ?? $reason,
            $rendu,
        ));
    }

    private function rembourse(Bet $mise, string $motif): void
    {
        $mise->refund();

        $this->ledger->append(new LedgerEntry(
            $mise->getEvent(),
            $mise->getParticipant(),
            $mise->getAmount(),
            LedgerKind::BetRefund,
            IdempotencyKey::refund($mise->getId()),
            \mb_substr(\sprintf('+%d · remboursé : %s', $mise->getAmount(), $motif), 0, 120),
            ReferenceType::Bet,
            $mise->getId(),
        ));
    }
}
