<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les règles du marché : cagnotte de départ, plafond de mise, amorce de la
 * maison et récompenses de terrain.
 */
final readonly class BettingConfig
{
    public function __construct(
        public int $startingTokens,
        public float $maxStakeRatio,
        public int $houseSeed,
        public RewardsConfig $rewards,
    ) {
    }
}
