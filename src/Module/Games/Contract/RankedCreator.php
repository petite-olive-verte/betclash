<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Une ligne du classement des créateurs, telle que les écrans la lisent
 * (MVP-23, doc/14-design-brief.md §7 « RankingRow »).
 *
 * Les `points` sont ceux des votes 3·2·1, cumulés sur les scrutins dépouillés —
 * pas des points de duel, et pas des jetons.
 */
final readonly class RankedCreator
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public int $rank,
        public int $points,
    ) {
    }
}
