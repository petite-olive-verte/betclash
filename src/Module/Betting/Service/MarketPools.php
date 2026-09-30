<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\Odds;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\LedgerEntryRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Les cagnottes d'un marché, camp par camp — donc ses cotes
 * (doc/06-paris-et-cotes.md §3, doc/02-base-de-donnees.md §10).
 *
 * Rien n'est stocké : une cagnotte est la somme des mises encore posées et de
 * ce que la maison a apporté sur le camp. Une mise retirée en sort du même
 * coup, sans qu'on ait à défaire un compteur.
 *
 * Une mise arrivée après la fermeture du guichet n'y entre jamais (#130,
 * ADR-024). La règle vit sur `Entity\Bet` ; ici on l'applique, et c'est le
 * seul calcul de cagnotte du module — la cote affichée et celle qui paie en
 * sortent toutes deux, donc l'écran et la caisse ne peuvent pas diverger.
 *
 * Un marché **réglé** garde sa cote de fermeture (#162). Au règlement, chaque
 * mise de la cagnotte passe `won` ou `lost` et cesse d'être « encore posée » :
 * lire les seules actives ne laisserait que l'amorce de la maison, et la tuile
 * du gagnant afficherait 2,00. Les mises gagnées et perdues sont exactement
 * celles que le règlement a comptées — les tardives, elles, ont été rendues —,
 * donc la cagnotte de la fermeture se relit sans avoir été stockée.
 */
final readonly class MarketPools
{
    public function __construct(
        private BetRepository $bets,
        private LedgerEntryRepository $entries,
    ) {
    }

    /**
     * Les mises qui font la cagnotte : celles encore posées et admises par le
     * guichet, ou, sur un marché réglé, celles que le règlement a payées ou
     * perdues.
     *
     * @return list<Bet>
     */
    private function staked(Market $market): array
    {
        if (MarketStatus::Settled === $market->getStatus()) {
            return $this->bets->settled($market);
        }

        return \array_values(\array_filter(
            $this->bets->actives($market),
            static fn (Bet $bet): bool => $bet->countsInPool(),
        ));
    }

    public function odds(Market $market): Odds
    {
        return Odds::fromPools($this->pools($market));
    }

    /**
     * @return array<string, int> outcomeId => jetons, maison comprise
     */
    public function pools(Market $market): array
    {
        $outcomes = $market->getOutcomes();
        $pools = [];

        foreach ($outcomes as $outcome) {
            $pools[$outcome->getId()->toRfc4122()] = 0;
        }

        foreach ($this->staked($market) as $bet) {
            $outcome = $bet->getOutcome()->getId()->toRfc4122();
            $pools[$outcome] = ($pools[$outcome] ?? 0) + $bet->getAmount();
        }

        $identifiers = \array_map(static fn ($outcome): Uuid => $outcome->getId(), $outcomes);

        foreach ($this->entries->houseSeedsByOutcome($identifiers) as $outcome => $seed) {
            $pools[$outcome] = ($pools[$outcome] ?? 0) + $seed;
        }

        return $pools;
    }
}
