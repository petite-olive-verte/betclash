<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Le format du dimanche : combien d'équipes, en combien de manches gagnantes,
 * et ce qu'un score vaut en points.
 *
 * Le barème est **le sien**, et non celui des duels emprunté au passage :
 * Teams n'a pas le droit d'importer `Duels\Domain\Verdict`
 * (doc/01-architecture.md §3.4), et un module qui lirait la configuration d'un
 * autre pour se régler serait la même frontière franchie par la porte de
 * derrière. Il ne coïncide plus avec celui des duels depuis #134 : le samedi se
 * gagne en 3 manches, le dimanche en 2, et chaque barème se valide contre le
 * `legs_to_win` de sa propre section.
 */
final readonly class TeamsConfig
{
    /**
     * @param array<string, int> $points barème indexé par score en manches, « 2-0 » vue de l'équipe gagnante
     */
    public function __construct(
        public int $count,
        public int $legsToWin,
        public array $points,
    ) {
    }

    /**
     * Les points d'une équipe qui a gagné $legsFor manches contre
     * $legsAgainst.
     */
    public function pointsFor(int $legsFor, int $legsAgainst): int
    {
        return $this->points[\sprintf('%d-%d', $legsFor, $legsAgainst)] ?? 0;
    }
}
