<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Une ligne d'un bulletin : un jeu, son rang, et ce qu'il rapporte
 * (doc/12-glossaire.md « Vote 3·2·1 »).
 */
final readonly class BallotEntry
{
    public function __construct(
        public string $gameId,
        public int $rank,
        public int $points,
    ) {
    }
}
