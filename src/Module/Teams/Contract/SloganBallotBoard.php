<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Le vote du slogan tel que le mur le montre (#280) : les slogans en lice et
 * combien ont voté, jamais qui mène.
 */
final readonly class SloganBallotBoard
{
    /**
     * @param list<TeamSlogan> $slogans  les slogans en lice, par rang d'équipe ; vide tant que le vote n'est pas ouvert
     * @param bool             $revealed le vote est ouvert ou passé : les slogans se lisent
     */
    public function __construct(
        public array $slogans,
        public int $voters,
        public int $players,
        public bool $open,
        public bool $revealed,
    ) {
    }
}
