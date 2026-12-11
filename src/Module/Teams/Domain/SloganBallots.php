<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Un slogan au scrutin et les places que les bulletins lui ont données
 * (#280) : 1, 2 ou 3, une par bulletin qui l'a classé.
 */
final readonly class SloganBallots
{
    /**
     * @param list<int> $ranks
     */
    public function __construct(
        public string $teamId,
        public string $teamName,
        public int $seed,
        public string $slogan,
        public array $ranks,
    ) {
    }
}
