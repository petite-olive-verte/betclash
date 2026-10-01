<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

/**
 * Une ligne du classement individuel, telle que les autres modules la lisent
 * (MVP-15, MVP-17).
 *
 * Elle est plate à dessein : l'instantané Doctrine reste chez Duels, et seul
 * ce qui s'affiche en sort. Un module n'importe d'un autre que ses évènements
 * et ses contrats (doc/01-architecture.md §3.4) — faire voyager l'entité
 * serait cette frontière franchie.
 */
final readonly class RankedPlayer
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public int $rank,
        public int $points,
        public int $wins,
        public int $losses,
        public int $legsDiff,
        public int $buchholz,
        /** Les points retirés par le commissaire, négatifs, déjà déduits de `points`. */
        public int $penalty = 0,
        /** Le rang d'avant son dernier changement, `null` s'il n'a jamais bougé (#189). */
        public ?int $previousRank = null,
    ) {
    }

    /**
     * Les places gagnées depuis le dernier changement de rang : positif quand
     * le joueur monte, négatif quand il descend, zéro s'il n'a jamais bougé.
     */
    public function movement(): int
    {
        return null === $this->previousRank ? 0 : $this->previousRank - $this->rank;
    }
}
