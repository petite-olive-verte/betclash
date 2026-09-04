<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Une ligne du classement par équipe, telle que les autres modules la lisent
 * (MVP-21).
 *
 * Plate à dessein, comme `Duels\Contract\RankedPlayer` : l'entité reste chez
 * Teams, et seul ce qui s'affiche en sort (doc/01-architecture.md §3.4).
 */
final readonly class RankedTeam
{
    public function __construct(
        public string $teamId,
        public string $name,
        public int $rank,
        public int $points,
        public int $wins,
        public int $losses,
        public int $legsDiff,
    ) {
    }
}
