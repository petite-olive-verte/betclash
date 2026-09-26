<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Une ligne du classement du champion absolu (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * `ranks` porte les quatre rangs projetés, dans l'ordre où les classements ont
 * été donnés, et `total` leur somme. Les deux sont conservés parce que le mur
 * les montre : un champion absolu qu'on ne peut pas recalculer depuis l'écran
 * est un champion qu'on discute.
 */
final readonly class RankSumRow
{
    /**
     * @param list<int> $ranks
     */
    public function __construct(
        public string $participantId,
        public int $rank,
        public int $total,
        public array $ranks,
    ) {
    }
}
