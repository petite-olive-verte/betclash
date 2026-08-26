<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Ce à quoi une écriture se rattache, quand elle se rattache à quelque chose
 * (doc/02-base-de-donnees.md §7). La cagnotte de départ, elle, ne référence
 * rien : elle naît de l'entrée dans la partie.
 */
enum ReferenceType: string
{
    case Market = 'market';
    case Bet = 'bet';
    case Duel = 'duel';
    case TeamMatch = 'team_match';
    case Game = 'game';
    case Penalty = 'penalty';
    case Manual = 'manual';
}
