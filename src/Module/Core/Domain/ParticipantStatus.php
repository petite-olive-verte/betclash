<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * `withdrawn` = forfait : ses duels en suspens sont **annulés**, et la rotation
 * du tour suivant se recompose sans lui (ADR-025).
 */
enum ParticipantStatus: string
{
    case Active = 'active';
    case Withdrawn = 'withdrawn';
    case Kicked = 'kicked';
}
