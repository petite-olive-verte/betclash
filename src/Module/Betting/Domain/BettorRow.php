<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Une ligne du classement des parieurs (MVP-17,
 * doc/14-design-brief.md §7 « RankingRow »).
 *
 * Le `net` est la somme des seules écritures de pari — mise, retrait, gain,
 * remboursement — et non la cagnotte : sinon le champion des duels serait
 * aussi meilleur parieur, ce que doc/02-base-de-donnees.md §10 écarte
 * explicitement.
 */
final readonly class BettorRow
{
    public function __construct(
        public string $participantId,
        public int $rank,
        public int $net,
    ) {
    }
}
