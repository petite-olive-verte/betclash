<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Un match tel que la rotation le propose : deux équipes, son rang dans le
 * tour, et ce qu'il a fallu relâcher pour le poser (doc/03-flow-partie.md §6).
 *
 * Pas de jeu ici : c'est le tour qui porte le jeu (#148), et la publication le
 * copie sur chaque match.
 *
 * `number` est un **ordre d'exécution**, pas une étiquette : il ne se joue
 * qu'un match à la fois, sans quoi la rotation `public = toutes les équipes −
 * {a, b}` du même §6 ne laisserait personne pour parier.
 */
final readonly class TeamPairing
{
    /**
     * La seule contrainte que la rotation relâche : deux équipes qui se sont
     * déjà rencontrées dans la partie (#148). La valeur est celle que
     * `team_match.relaxations` écrit, et celle du samedi.
     */
    public const string REMATCH = 'rematch';

    /**
     * @param list<string> $relaxations vide quand rien n'a été relâché
     */
    public function __construct(
        public int $number,
        public string $a,
        public string $b,
        public array $relaxations = [],
    ) {
    }

    public function isRematch(): bool
    {
        return \in_array(self::REMATCH, $this->relaxations, true);
    }

    public function opposes(string $teamId): bool
    {
        return $this->a === $teamId || $this->b === $teamId;
    }
}
