<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * L'état d'un tour d'équipes, tel que le desk le lit (#148, #149).
 *
 * Il n'est pas en base : il se déduit des matchs du tour, et c'est
 * `TeamRound::state()` qui le déduit. Il porte son libellé et son glyphe comme
 * `Duels\Domain\RoundStatus`, pour que les deux onglets de Les tours disent la
 * même chose.
 */
enum TeamRoundState
{
    case Published;
    case Running;
    case Closed;

    public function label(): string
    {
        return match ($this) {
            self::Published => 'Publié',
            self::Running => 'En cours',
            self::Closed => 'Terminé',
        };
    }

    /**
     * Le glyphe de l'état, toujours suivi de son libellé (doc/14-design-brief.md
     * §5.4).
     */
    public function glyph(): string
    {
        return match ($this) {
            self::Published => '⏳',
            self::Running => '▶️',
            self::Closed => '✅',
        };
    }
}
