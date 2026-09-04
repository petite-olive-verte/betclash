<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Une ligne du classement par équipe (MVP-21, doc/03-flow-partie.md §8).
 *
 * Elle porte le rang **et** ce qui l'a produit : la salle lit les points, le
 * commissaire regarde le départage quand deux équipes se tiennent.
 */
final readonly class TeamRankingRow
{
    public function __construct(
        public string $teamId,
        public int $rank,
        public int $points,
        public int $wins,
        public int $losses,
        public int $legsFor,
        public int $legsAgainst,
    ) {
    }

    /** Le premier départage après les points (doc/03-flow-partie.md §8). */
    public function legsDiff(): int
    {
        return $this->legsFor - $this->legsAgainst;
    }
}
