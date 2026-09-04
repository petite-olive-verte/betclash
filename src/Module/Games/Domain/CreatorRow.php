<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Une ligne du classement des créateurs (MVP-23,
 * doc/14-design-brief.md §7 « RankingRow »).
 */
final readonly class CreatorRow
{
    public function __construct(
        public string $participantId,
        public int $rank,
        public int $points,
    ) {
    }
}
