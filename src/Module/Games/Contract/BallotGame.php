<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Un jeu en lice, et qui l'a apporté. Le parrain est nul pour un jeu de
 * l'organisateur.
 */
final readonly class BallotGame
{
    public function __construct(
        public string $name,
        public string $glyph,
        public string $format,
        public ?string $sponsor,
    ) {
    }
}
