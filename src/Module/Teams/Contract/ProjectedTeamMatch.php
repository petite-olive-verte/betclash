<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Domain\TeamMatchStatus;

/**
 * Le match d'équipe qui prend le mur (MVP-22).
 *
 * Il n'est **pas orienté**, à la différence de `PlayerTeamMatch` : le mur
 * montre la salle, pas un point de vue. Les deux équipes y sont à égalité,
 * côte à côte, et c'est le verdict qui départage en dorant l'une des deux.
 * C'est la distinction que `Duels\Contract` pose déjà entre `PlayerDuel` et
 * `ProjectedDuel`.
 *
 * Le marché n'y est pas : sa localisation appartient à Betting, et l'écran
 * compose les deux (doc/01-architecture.md §3.4).
 */
final readonly class ProjectedTeamMatch
{
    public function __construct(
        public string $teamMatchId,
        public TeamMatchStatus $status,
        public int $number,
        public string $teamAId,
        public string $teamA,
        public string $teamBId,
        public string $teamB,
        public ?string $game,
        public int $scoreA,
        public int $scoreB,
        public ?string $winnerId,
        /** Comment il se gagne : l'écran en tire l'unité du score (#277). */
        public ScoringMode $scoring,
        /** Réglé à égalité de points, au départage (#277). */
        public bool $wonOnTiebreak,
        /** Le jeu ouvre des paris : le match aura son moment des paris (#294). */
        public bool $opensBets = true,
        /** Le moment des paris est en cours : le mur appelle à parier (#294). */
        public bool $takingBets = false,
    ) {
    }

    /** Annoncé, avec paris, guichet pas encore ouvert : le mur prévient (#294). */
    public function awaitsBets(): bool
    {
        return $this->opensBets && TeamMatchStatus::Announced === $this->status && !$this->takingBets;
    }

    /** Cette équipe-ci a-t-elle gagné ? C'est elle qui passe en or. */
    public function hasWon(string $teamId): bool
    {
        return null !== $this->winnerId && $this->winnerId === $teamId;
    }
}
