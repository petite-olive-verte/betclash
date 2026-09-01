<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Shared\Config\DuelsConfig;

/**
 * Ce qu'un score en manches vaut en points, des deux côtés
 * (doc/03-flow-partie.md §3.2).
 *
 * Il sert deux fois, et c'est pour ça qu'il existe : au moment de régler le
 * duel, et une seconde avant — sur l'écran de confirmation, qui annonce au
 * greffier ce que son appui va figer (artboard « Desk · Confirmation »).
 * Annoncer autre chose que ce qu'on écrit serait le pire des mensonges de cet
 * écran-là.
 */
final readonly class Verdict
{
    private function __construct(
        public int $legsA,
        public int $legsB,
        public int $pointsA,
        public int $pointsB,
    ) {
    }

    public static function of(int $legsA, int $legsB, DuelsConfig $scale): self
    {
        return new self(
            $legsA,
            $legsB,
            $scale->pointsFor($legsA, $legsB),
            $scale->pointsFor($legsB, $legsA),
        );
    }

    /** Le score vu du vainqueur, pour les écrans qui parlent de lui. */
    public function winnerIsA(): bool
    {
        return $this->legsA > $this->legsB;
    }
}
