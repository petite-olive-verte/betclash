<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\RoundStatus;

/**
 * Un bloc de la grille : un tour, son jeu et ses duels (MVP-17, #99).
 *
 * Le jeu est celui du **tour** : tout le monde y joue, chacun son tour, et le
 * répéter sur chaque carte serait le dire huit fois. Un jeu retiré du catalogue
 * après coup n'a plus de nom, et l'écran s'en passe.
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
        public ?string $game,
        public array $duels,
    ) {
    }
}
