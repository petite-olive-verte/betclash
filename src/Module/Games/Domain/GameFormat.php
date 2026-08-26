<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Un jeu se joue en duel, en équipe, ou les deux.
 */
enum GameFormat: string
{
    case Duel = 'duel';
    case Team = 'team';
    case Both = 'both';

    public function fitsDuel(): bool
    {
        return self::Duel === $this || self::Both === $this;
    }

    public function fitsTeam(): bool
    {
        return self::Team === $this || self::Both === $this;
    }
}
