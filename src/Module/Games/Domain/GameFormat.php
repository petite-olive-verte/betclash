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

    /**
     * Ce qu'on en lit à l'écran. Le libellé vit ici plutôt que dans les
     * gabarits, où la liste du catalogue et le sélecteur du formulaire en
     * tiendraient chacun leur copie.
     */
    public function label(): string
    {
        return match ($this) {
            self::Duel => 'En duel',
            self::Team => 'En équipe',
            self::Both => 'Les deux',
        };
    }

    public function fitsDuel(): bool
    {
        return self::Duel === $this || self::Both === $this;
    }

    public function fitsTeam(): bool
    {
        return self::Team === $this || self::Both === $this;
    }
}
