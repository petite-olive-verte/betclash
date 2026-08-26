<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Le format du dimanche : combien d'équipes, en combien de manches gagnantes.
 */
final readonly class TeamsConfig
{
    public function __construct(
        public int $count,
        public int $legsToWin,
    ) {
    }
}
