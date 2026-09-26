<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Le format des duels : manches gagnantes, barème.
 *
 * Le nombre de tours n'y est plus : depuis MVP-13b (#99), un tour se joue à un
 * jeu, et il y a autant de tours que de jeux de duel au catalogue. Le régler
 * ici en ferait un second réglage, qui finirait par contredire le premier.
 */
final readonly class DuelsConfig
{
    /**
     * @param array<string, int> $points barème indexé par score en manches, « 2-0 » vue du vainqueur
     */
    public function __construct(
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
