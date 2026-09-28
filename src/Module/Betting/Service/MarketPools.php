<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\Odds;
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
 */
final readonly class MarketPools
{
    public function __construct(
        private BetRepository $bets,
        private LedgerEntryRepository $entries,
    ) {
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

        foreach ($this->bets->actives($market) as $bet) {
            if (!$bet->countsInPool()) {
                continue;
            }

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
