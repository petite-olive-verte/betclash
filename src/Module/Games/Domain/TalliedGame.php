<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Le verdict d'un scrutin : le jeu élu et ce qu'il a totalisé
 * (MVP-23, doc/03-flow-partie.md §7).
 */
final readonly class TalliedGame
{
    public function __construct(
        public string $gameId,
        public string $name,
        public int $points,
    ) {
    }
}
