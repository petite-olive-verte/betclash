<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Une ligne du classement individuel (doc/02-base-de-donnees.md §4,
 * doc/14-design-brief.md §7 « RankingRow »).
 *
 * Elle porte le rang **et** ce qui l'a produit : les écrans montrent les
 * points, le desk regarde le départage quand deux joueurs se tiennent.
 */
final readonly class RankingRow
{
    public function __construct(
        public string $participantId,
        public int $rank,
        public int $points,
        public int $wins,
        public int $losses,
        public int $legsFor,
        public int $legsAgainst,
        public int $buchholz,
        /** Les points retirés par le commissaire, négatifs, déjà déduits de `points` (MVP-26). */
        public int $penalty = 0,
    ) {
    }

    /** Le troisième départage : ce qu'on a pris de plus qu'on n'a laissé. */
    public function legsDiff(): int
    {
        return $this->legsFor - $this->legsAgainst;
    }
}
