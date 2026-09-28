<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * `withdrawn` = forfait : ses duels en suspens sont **annulés**, et le
 * round-robin du tour suivant se recompose sans lui (ADR-022).
 */
enum ParticipantStatus: string
{
    case Active = 'active';
    case Withdrawn = 'withdrawn';
    case Kicked = 'kicked';
}
