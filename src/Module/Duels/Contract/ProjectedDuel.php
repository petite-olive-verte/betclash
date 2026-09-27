<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Le duel qui prend le mur (MVP-18, artboards « Maître · Duel en cours,
 * marché ouvert », « ...paris fermés », « ...verdict »).
 *
 * Il n'est **pas orienté**, à la différence de `PlayerDuel` : le mur montre la
 * salle, pas un point de vue. Les deux camps y sont à égalité, côte à côte,
 * et c'est le verdict qui départage en dorant l'un des deux.
 *
 * Il porte l'identifiant de chaque joueur, pour une raison qui lui est propre :
 * l'écran maître pose leur rang sous leur avatar — « 1re · 16 pts » — et il
 * lui faut de quoi les retrouver dans le classement, que Core compose depuis
 * un autre contrat.
 *
 * Le marché n'y est pas : sa localisation appartient à Betting, et l'écran
 * compose les deux (doc/01-architecture.md §3.4).
 */
final readonly class ProjectedDuel
{
    public function __construct(
        public string $duelId,
        public DuelStatus $status,
        public int $round,
        public string $playerAId,
        public string $playerA,
        public string $avatarA,
        public string $playerBId,
        public string $playerB,
        public string $avatarB,
        public ?string $game,
        public ?int $position,
        public int $scoreA,
        public int $scoreB,
        public ?string $winnerId,
        public int $pointsA,
        public int $pointsB,
    ) {
    }

    /** Ce camp-ci a-t-il gagné ? C'est lui qui passe en or. */
    public function hasWon(string $participantId): bool
    {
        return null !== $this->winnerId && $this->winnerId === $participantId;
    }
}
