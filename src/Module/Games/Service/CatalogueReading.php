<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

/**
 * Les nombres que le desk lit avant de lancer la partie (MVP-23b #98,
 * MVP-13b #99, MVP-13c #123) : combien de jeux se jouent en duel, combien de
 * tours chacun demande au vu de l'effectif, combien cela fait de tours en tout,
 * et combien de duels chaque tour enchaînera.
 *
 * Le catalogue borne les **jeux**, pas les tours : un jeu donne son round-robin
 * entier, et « 8 jeux, donc 8 tours » était faux (#123).
 *
 * `players` voyage avec les autres pour que la phrase affichée reste close :
 * « 2 duels par tour à 5 joueurs » se vérifie de tête, et les nombres ne
 * peuvent pas venir de deux populations différentes.
 */
final readonly class CatalogueReading
{
    public function __construct(
        public int $duelGames,
        public int $players,
        public int $duelsPerRound,
        public int $roundsPerGame,
    ) {
    }

    /**
     * L'effectif impair laisse un joueur sans adversaire à chaque tour : sa
     * ligne s'ajoute à la file, et la phrase du desk la compte séparément —
     * `duelsPerRound` reste le nombre de duels qui comptent (#123).
     */
    public function hasJoker(): bool
    {
        return $this->players >= 2 && 0 !== $this->players % 2;
    }

    /**
     * Les tours d'un jeu : N−1 à effectif pair, N à effectif impair — la place
     * vide du cercle en ajoute un (doc/08-appariement-suisse.md §1).
     *
     * L'arithmétique est recopiée de `Duels\Domain\PlayerRoundRobin::rounds()`
     * plutôt qu'importée : Games ne peut lire de Duels que ses évènements et ses
     * contrats (doc/01-architecture.md §3.4), et Duels est optionnel. Un test
     * unitaire oppose les deux pour que la copie ne dérive pas.
     */
    public static function roundsPerGame(int $players): int
    {
        if ($players < 2) {
            return 0;
        }

        return 0 === $players % 2 ? $players - 1 : $players;
    }

    /** Tous les tours que le catalogue promet, au vu de l'effectif du moment. */
    public function rounds(): int
    {
        return $this->duelGames * $this->roundsPerGame;
    }
}
