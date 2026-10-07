<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le jour que vit l'espace commissaire (#257) : ce qui décide des sections que
 * « Plus » propose, et de l'onglet Saisie.
 *
 * Il se lit sur les phases **atteintes** (`Event::deskDay()`), pas sur la
 * seule active : pendant le vote, la phase des équipes est close, et c'est
 * toujours dimanche.
 */
enum DeskDay: string
{
    /** Brouillon ou ouverte : on prépare la partie, rien ne se joue encore. */
    case BeforeLaunch = 'before_launch';

    /** Lancée, la phase des équipes pas encore atteinte : les duels. */
    case Saturday = 'saturday';

    /** La phase des équipes est atteinte : les matchs, jusqu'au bout. */
    case Sunday = 'sunday';

    public function isLaunched(): bool
    {
        return self::BeforeLaunch !== $this;
    }

    public function isSunday(): bool
    {
        return self::Sunday === $this;
    }
}
