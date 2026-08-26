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

    public function __invoke(Market $market, Outcome $gagnant): void
    {
        $verse = $this->entityManager->wrapInTransaction(
            function () use ($market, $gagnant): int {
                // Les cotes se lisent **avant** que les mises quittent la
                // cagnotte : c'est la photo de la fermeture qui paie.
                $cotes = $this->pools->odds($market);
                $mises = $this->bets->actives($market);

                $reglement = Settlement::compute(
                    $cotes,
                    $gagnant->getId()->toRfc4122(),
                    \array_map(static fn (Bet $mise) => $mise->toPlacedBet(), $mises),
                );

                $market->settle($gagnant);

                foreach ($mises as $mise) {
                    $this->regle($mise, $reglement);
                }

                $arrondi = $reglement->houseRounding();

                if ($arrondi > 0) {
                    $this->ledger->append(new LedgerEntry(
                        $market->getEvent(),
                        null,
                        -$arrondi,
                        LedgerKind::HouseRounding,
                        IdempotencyKey::houseRounding($market->getId()),
                        \sprintf('Arrondi de %d jeton%s à la charge de la maison', $arrondi, $arrondi > 1 ? 's' : ''),
                        ReferenceType::Market,
                        $market->getId(),
                    ));
                }

                $this->entityManager->flush();

                return $reglement->totalPaid();
            },
        );

        $this->bus->dispatch(new MarketSettled(
            $market->getId(),
            $market->getEvent()->getId(),
            $gagnant->getId(),
            $verse,
        ));
    }

    private function regle(Bet $mise, Settlement $reglement): void
    {
        $gain = $reglement->payoutFor($mise->getId()->toRfc4122());

        if (0 === $gain) {
            $mise->lose();

            return;
        }

        $mise->win($gain);

        $this->ledger->append(new LedgerEntry(
            $mise->getEvent(),
            $mise->getParticipant(),
            $gain,
            LedgerKind::BetPayout,
            IdempotencyKey::settlement($mise->getId()),
            \sprintf('+%d · pari sur %s', $gain, $mise->getOutcome()->getLabel()),
            ReferenceType::Bet,
            $mise->getId(),
        ));
    }
}
