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

    /**
     * La clé de l'icône qui précède le libellé de la phase au programme :
     * `icon()` la rend en Lucide (#165, ADR-037).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Duels => 'duel',
            self::Draft, self::TeamMatches => 'team',
            self::Vote => 'vote',
            self::Ceremony => 'trophy',
            self::Free => 'game',
        };
    }
}
