<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Un slogan au dépouillement du vote (#280) : ce que la cérémonie révèle
 * (#281), de la troisième place à la première.
 */
final readonly class RankedSlogan
{
    public function __construct(
        public string $teamId,
        public string $teamName,
        public int $seed,
        public string $slogan,
        public int $points,
        public int $rank,
    ) {
    }
}
