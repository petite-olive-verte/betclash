<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Sur quoi porte un marché (doc/02-base-de-donnees.md §6). Le MVP n'ouvre que
 * `winner` — les paris annexes sont coupés (doc/13-tickets.md §1) — mais la
 * liste entière fige le vocabulaire de la colonne, qu'une valeur ajoutée après
 * coup obligerait à migrer.
 */
enum MarketKind: string
{
    case Winner = 'winner';
    case ExactScore = 'exact_score';
    case Margin = 'margin';
    case BestPlayer = 'best_player';
}
