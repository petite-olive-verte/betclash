<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

/**
 * Les nombres que le desk lit avant de lancer la partie (MVP-23b #98,
 * MVP-13b #99, MVP-13d #133) : combien de jeux se jouent en duel, combien cela
 * fait de tours, et combien de duels chaque tour enchaînera.
 *
 * Le catalogue borne les **jeux**, et donc les tours : un jeu donne un seul
 * tour, et la rotation des adversaires avance d'un jeu au suivant (#133). Il n'y
 * a plus d'arithmétique de round-robin à recopier de Duels — ce que la frontière
 * inter-module (doc/01-architecture.md §3.4) rendait pénible, la règle le rend
 * inutile.
 *
 * `players` voyage avec les autres pour que la phrase affichée reste close :
 * « 3 duels par tour à 5 joueurs » se vérifie de tête, et les nombres ne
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

    /**
     * L'effectif impair laisse une place vide à chaque tour, et elle est
     * **pourvue** : le duel joker qui en sort est déjà dans `duelsPerRound`,
     * parce qu'il se joue, se parie et compte comme les autres (#135). La
     * phrase du desk ne l'ajoute donc plus, elle le nomme.
     */
    public function hasJoker(): bool
    {
        return $this->players >= 2 && 0 !== $this->players % 2;
    }

    /**
     * Tous les tours que le catalogue promet : un par jeu de duel (#133).
     *
     * Sous deux joueurs il n'y a personne à apparier, et le desk ne promet pas
     * des tours qui ne se joueront pas.
     */
    public function rounds(): int
    {
        return $this->players < 2 ? 0 : $this->duelGames;
    }
}
