<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\RoundStatus;

/**
 * Un bloc de la grille : un tour et ses duels (MVP-17).
 *
 * La grille se range par tour parce que doc/03-flow-partie.md §4 pose le
 * chevauchement comme le cas normal — un seul tour à l'écran en cacherait un
 * vivant. Le bloc porte donc son numéro, et le lecteur ne confond pas le tour
 * qu'il joue et celui sur lequel il parie.
 */
final readonly class GridRound
{
    /**
     * @param list<GridDuel> $duels
     */
    public function __construct(
        public int $number,
        public RoundStatus $status,
        public array $duels,
    ) {
    }
}
