<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Un match tel que le round robin le propose : deux équipes et son rang dans
 * l'ordre de passage (doc/03-flow-partie.md §6).
 *
 * Pas de jeu ni de terrain ici, contrairement à `Duels\Domain\PairedDuel` :
 * l'appariement des duels choisit le jeu parce qu'il en dépend — il s'interdit
 * de rejouer le même —, alors que le round robin est fixé par le seul nombre
 * d'équipes. Le jeu se pose après, au moment d'écrire les matchs.
 *
 * `number` est un **ordre d'exécution**, pas une étiquette : il ne se joue
 * qu'un match à la fois, sans quoi la rotation `public = toutes les équipes −
 * {a, b}` du même §6 ne laisserait personne pour parier.
 */
final readonly class TeamPairing
{
    public function __construct(
        public int $number,
        public string $a,
        public string $b,
    ) {
    }

    public function opposes(string $teamId): bool
    {
        return $this->a === $teamId || $this->b === $teamId;
    }
}
