<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

/**
 * Les trois nombres que le desk lit avant de lancer la partie (MVP-23b, #98) :
 * combien de jeux se jouent en duel, combien de terrains ils offrent en tout, et
 * combien il en faudra par tour au vu de l'effectif.
 *
 * `players` voyage avec `needed` pour que la phrase affichée reste close : « il
 * en faudra 2 par tour à 4 joueurs » se vérifie de tête, et les deux nombres ne
 * peuvent pas venir de deux populations différentes.
 */
final readonly class CatalogueReading
{
    public function __construct(
        public int $duelGames,
        public int $tables,
        public int $players,
        public int $needed,
    ) {
    }
}
