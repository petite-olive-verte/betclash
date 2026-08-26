<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce que l'activation d'une phase déclenche (doc/03-flow-partie.md §2).
 */
enum PhaseKind: string
{
    case Duels = 'duels';
    case Draft = 'draft';
    case TeamMatches = 'team_matches';
    case Vote = 'vote';
    case Ceremony = 'ceremony';
    case Free = 'free';
}
