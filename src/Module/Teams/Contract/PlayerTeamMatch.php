<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Domain\TeamMatchStatus;

/**
 * Le match d'équipe du moment, tourné du côté de qui le lit (MVP-22).
 *
 * Il porte les deux cartes du dimanche, et `mine` dit laquelle : le lecteur
 * est d'un des deux camps — « ton match », son équipe d'abord, ses manches à
 * lui — ou il ne l'est pas, et il est le public de ce match
 * (doc/12-glossaire.md, « Rotation : `public = teams − {a, b}` »). Dans les
 * deux cas c'est le **même** match : il ne s'en joue qu'un à la fois.
 *
 * Sans `mine`, `teamName` est simplement le premier camp : le public n'a pas
 * de côté, et l'écran met les deux équipes à égalité.
 *
 * Ce qui n'y est pas — les cotes du marché, le rang des deux équipes — est
 * coupé de cet écran par le MVP, pas oublié. L'adresse du marché n'y est pas
 * non plus : elle appartient à Betting, et l'écran compose les deux
 * (doc/01-architecture.md §3.4).
 */
final readonly class PlayerTeamMatch
{
    public function __construct(
        public string $teamMatchId,
        public TeamMatchStatus $status,
        public int $number,
        public bool $mine,
        public string $teamName,
        public string $opponentName,
        public int $legs,
        public int $opponentLegs,
        public int $legsToWin,
        public ?string $game,
        public bool $won,
        /** Comment il se gagne : l'écran en tire l'unité du score (#277). */
        public ScoringMode $scoring,
        /** Réglé à égalité de points, au départage (#277). */
        public bool $wonOnTiebreak,
        /** Le desk a ouvert les paris au mur, le match n'est pas lancé (#294). */
        public bool $takingBets = false,
    ) {
    }

    /**
     * Le guichet est-il encore ouvert ? La première manche ferme les paris
     * (doc/12-glossaire.md, « Manche de match ») : l'état du match suffit à le
     * dire, sans aller demander le sien au marché.
     */
    public function isBettable(): bool
    {
        return TeamMatchStatus::Announced === $this->status;
    }
}
