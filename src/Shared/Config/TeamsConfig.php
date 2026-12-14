<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Le format du dimanche : combien de joueurs par équipe, en combien de manches
 * gagnantes, et ce qu'un score vaut en points.
 *
 * C'est la **taille** d'une équipe qui se règle, et non leur nombre : celui-ci
 * se déduit de l'effectif du moment (#137). Le fichier ne donne ici que la
 * valeur proposée au commissaire, qui la change au desk avant de former.
 *
 * Le barème est **le sien**, et non celui des duels emprunté au passage :
 * Teams n'a pas le droit d'importer `Duels\Domain\Verdict`
 * (doc/01-architecture.md §3.4), et un module qui lirait la configuration d'un
 * autre pour se régler serait la même frontière franchie par la porte de
 * derrière. Il vaut celui des duels depuis #148, où le dimanche a pris le
 * format du samedi, 3 manches gagnantes. Chaque barème se valide quand même
 * contre le `legs_to_win` de sa propre section.
 */
final readonly class TeamsConfig
{
    /**
     * @param array<string, int> $points barème indexé par score en manches, « 3-0 » vue de l'équipe gagnante
     */
    public function __construct(
        public int $size,
        public int $legsToWin,
        public array $points,
    ) {
    }

    /**
     * Ce que rapporte une victoire hors manches — aux points, au dernier
     * survivant (#277) : le meilleur gain du barème, celui d'une victoire nette.
     * Une partie qui ne joue que ces modes se classe donc aux victoires.
     */
    public function pointsForAWin(): int
    {
        return [] === $this->points ? 1 : \max($this->points);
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
