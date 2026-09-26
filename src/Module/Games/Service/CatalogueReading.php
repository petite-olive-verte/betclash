<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

/**
 * Les trois nombres que le desk lit avant de lancer la partie (MVP-23b, #98,
 * MVP-13b, #99) : combien de jeux se jouent en duel — donc combien de tours le
 * samedi comptera — et combien de duels chaque tour enchaînera, au vu de
 * l'effectif.
 *
 * `players` voyage avec `duelsPerRound` pour que la phrase affichée reste close :
 * « 2 duels par tour à 5 joueurs » se vérifie de tête, et les deux nombres ne
 * peuvent pas venir de deux populations différentes.
 */
final readonly class CatalogueReading
{
    public function __construct(
        public int $duelGames,
        public int $players,
        public int $duelsPerRound,
    ) {
    }
}
