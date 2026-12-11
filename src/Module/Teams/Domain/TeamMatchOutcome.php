<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeamMatch;

/**
 * Ce qu'un match d'équipe réglé laisse au classement (MVP-21) : deux équipes,
 * une gagnante, des manches et des points.
 *
 * Value object pur, sur le modèle de `Duels\Domain\DuelOutcome` : les équipes
 * ne sont que des identifiants, et `Domain/` n'importe pas Doctrine
 * (doc/01-architecture.md §3.3).
 *
 * Pas de match nul : il se joue en manches gagnantes, comme un duel.
 */
final readonly class TeamMatchOutcome
{
    public function __construct(
        public string $winnerTeamId,
        public string $loserTeamId,
        public int $winnerLegs,
        public int $loserLegs,
        public int $winnerPoints,
        public int $loserPoints,
    ) {
        if ('' === $winnerTeamId || '' === $loserTeamId) {
            throw new InvalidTeamMatch('Un match réglé nomme ses deux équipes.');
        }

        if ($winnerTeamId === $loserTeamId) {
            throw new InvalidTeamMatch('Un match oppose deux équipes, pas une équipe à elle-même.');
        }

        // À égalité, le départage a désigné le vainqueur (#277) : 18–18 se
        // règle, 17–18 jamais.
        if ($winnerLegs < $loserLegs) {
            throw new InvalidTeamMatch(\sprintf('Une équipe gagnante mène au nombre de manches, et celle-ci est menée %d–%d.', $winnerLegs, $loserLegs));
        }
    }
}
