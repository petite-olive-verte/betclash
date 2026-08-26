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
     * L'emoji qui précède le libellé de la phase au programme. Le système de
     * design impose l'emoji natif comme seule icône (doc/15-maquettes.md §3).
     */
    public function glyph(): string
    {
        return match ($this) {
            self::Duels => '🎯',
            self::Draft, self::TeamMatches => '👥',
            self::Vote => '🗳️',
            self::Ceremony => '🏆',
            self::Free => '🎲',
        };
    }
}
