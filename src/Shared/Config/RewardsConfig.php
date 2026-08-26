<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les jetons que le terrain verse à la cagnotte. Jamais l'inverse : la
 * passerelle est à sens unique (doc/10-securite.md §2).
 */
final readonly class RewardsConfig
{
    public function __construct(
        public int $duelWon,
        public int $teamMatchWon,
        public int $gameApproved,
        public int $bestGame,
    ) {
    }
}
