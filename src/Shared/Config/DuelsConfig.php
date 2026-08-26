<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Le format des duels : nombre de tours, manches gagnantes, barème.
 */
final readonly class DuelsConfig
{
    /**
     * @param array<string, int> $points barème indexé par score en manches, « 2-0 » vue du vainqueur
     */
    public function __construct(
        public int $rounds,
        public int $legsToWin,
        public array $points,
        public int $fixedMatchPenalty,
    ) {
    }

    /**
     * Les points d'un joueur qui a gagné $legsFor manches contre $legsAgainst.
     */
    public function pointsFor(int $legsFor, int $legsAgainst): int
    {
        return $this->points[\sprintf('%d-%d', $legsFor, $legsAgainst)] ?? 0;
    }
}
