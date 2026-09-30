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
     * La clé de l'icône de l'état, toujours suivie de son libellé : dehors, au
     * soleil, une icône seule ne se lit pas (#149, #165).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Published => 'pending',
            self::Running => 'live',
            self::Closed => 'done',
        };
    }
}
