<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

/**
 * Une ligne du classement des parieurs, telle que les écrans la lisent
 * (MVP-17, doc/02-base-de-donnees.md §10).
 *
 * Le `net` est celui des seuls paris — mises, retraits, gains,
 * remboursements — et non la cagnotte : sans quoi le champion des duels, payé
 * dix jetons par victoire, serait aussi meilleur parieur.
 */
final readonly class RankedBettor
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public int $rank,
        public int $net,
    ) {
    }
}
