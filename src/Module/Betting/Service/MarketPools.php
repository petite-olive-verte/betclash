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
        $camps = $market->getOutcomes();
        $pools = [];

        foreach ($camps as $camp) {
            $pools[$camp->getId()->toRfc4122()] = 0;
        }

        foreach ($this->bets->actives($market) as $mise) {
            $camp = $mise->getOutcome()->getId()->toRfc4122();
            $pools[$camp] = ($pools[$camp] ?? 0) + $mise->getAmount();
        }

        $identifiants = \array_map(static fn ($camp): Uuid => $camp->getId(), $camps);

        foreach ($this->entries->apportsMaisonParCamp($identifiants) as $camp => $apport) {
            $pools[$camp] = ($pools[$camp] ?? 0) + $apport;
        }

        return $pools;
    }
}
