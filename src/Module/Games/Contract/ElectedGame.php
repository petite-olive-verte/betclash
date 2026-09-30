<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Le jeu que la salle a élu, ses points 3·2·1, et qui l'a apporté — nul pour
 * un jeu de l'organisateur, qui gagne sans que personne ne touche la prime.
 */
final readonly class ElectedGame
{
    public function __construct(
        public string $name,
        public string $glyph,
        public string $format,
        public int $points,
        public ?string $sponsor,
        public ?string $sponsorAvatar,
    ) {
    }
}
