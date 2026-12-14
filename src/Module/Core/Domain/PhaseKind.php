<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce que l'activation d'une phase déclenche (doc/03-flow-partie.md §2).
 *
 * Le draft n'a pas de phase à lui (ADR-047) : il ouvre celle des matchs
 * d'équipe, et se ferme au premier tour d'équipes publié.
 */
enum PhaseKind: string
{
    case Slogans = 'slogans';
    case Duels = 'duels';
    case TeamMatches = 'team_matches';
    case Vote = 'vote';
    case SloganVote = 'slogan_vote';
    case Ceremony = 'ceremony';
    case Free = 'free';

    /**
     * La clé de l'icône qui précède le libellé de la phase au programme :
     * `icon()` la rend en Lucide (#165, ADR-037).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Slogans => 'write',
            self::Duels => 'duel',
            self::TeamMatches => 'team',
            self::Vote => 'vote',
            self::SloganVote => 'vote',
            self::Ceremony => 'trophy',
            self::Free => 'game',
        };
    }
}
