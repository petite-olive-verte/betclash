<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Domain\Settlement;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Event\MarketSettled;
use App\Module\Betting\Repository\BetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Régler un marché : la cagnotte entière revient aux parieurs du camp gagnant,
 * au prorata, arrondie au jeton supérieur (doc/06-paris-et-cotes.md §4).
 *
 * Le calcul est fait par le domaine pur ; ce service ne fait que le traduire en
 * lignes du livre de comptes, dans une transaction. Les jetons d'arrondi
 * viennent de la maison : le joueur n'en absorbe jamais un seul.
 *
 * Un marché déjà réglé n'est pas re-réglé : la machine à états refuse le
 * passage, et les clés d'idempotence du ledger tiennent la deuxième ligne.
 */
final readonly class SettleMarket
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetRepository $bets,
        private MarketPools $pools,
        private Ledger $ledger,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Market $market, Outcome $winner): void
    {
        $paid = $this->entityManager->wrapInTransaction(
            function () use ($market, $winner): int {
                // Les cotes se lisent **avant** que les mises quittent la
                // cagnotte : c'est la photo de la fermeture qui paie.
                $odds = $this->pools->odds($market);
                $bets = $this->bets->actives($market);

                $settlement = Settlement::compute(
                    $odds,
                    $winner->getId()->toRfc4122(),
                    \array_map(static fn (Bet $bet) => $bet->toPlacedBet(), $bets),
                );

                $market->settle($winner);

                foreach ($bets as $bet) {
                    $this->settle($bet, $settlement);
                }

                $rounding = $settlement->houseRounding();

                if ($rounding > 0) {
                    $this->ledger->append(new LedgerEntry(
                        $market->getEvent(),
                        null,
                        -$rounding,
                        LedgerKind::HouseRounding,
                        IdempotencyKey::houseRounding($market->getId()),
                        \sprintf('Arrondi de %d jeton%s à la charge de la maison', $rounding, $rounding > 1 ? 's' : ''),
                        ReferenceType::Market,
                        $market->getId(),
                    ));
                }

                $this->entityManager->flush();

                return $settlement->totalPaid();
            },
        );

        $this->bus->dispatch(new MarketSettled(
            $market->getId(),
            $market->getEvent()->getId(),
            $winner->getId(),
            $paid,
        ));
    }

    private function settle(Bet $bet, Settlement $settlement): void
    {
        $gain = $settlement->payoutFor($bet->getId()->toRfc4122());

        if (0 === $gain) {
            $bet->lose();

            return;
        }

        $bet->win($gain);

        $this->ledger->append(new LedgerEntry(
            $bet->getEvent(),
            $bet->getParticipant(),
            $gain,
            LedgerKind::BetPayout,
            IdempotencyKey::settlement($bet->getId()),
            \sprintf('+%d · pari sur %s', $gain, $bet->getOutcome()->getLabel()),
            ReferenceType::Bet,
            $bet->getId(),
        ));
    }
}
