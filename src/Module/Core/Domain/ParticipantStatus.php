<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * `withdrawn` = forfait : ses duels à venir deviennent des byes.
 */
enum ParticipantStatus: string
{
    case Active = 'active';
    case Withdrawn = 'withdrawn';
    case Kicked = 'kicked';
}
