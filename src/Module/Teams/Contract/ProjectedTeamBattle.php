<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Teams\Domain\TeamMatchStatus;

/**
 * La bataille telle que le mur la montre (#278) : toutes les équipes, puis le
 * survivant et son équipe.
 */
final readonly class ProjectedTeamBattle
{
    /**
     * @param list<array{name: string, seed: int}> $teams les équipes en lice, par rang
     */
    public function __construct(
        public string $teamBattleId,
        public TeamMatchStatus $status,
        public ?string $game,
        public array $teams,
        public ?string $survivor,
        public ?string $winner,
        public ?int $winnerSeed,
    ) {
    }
}
