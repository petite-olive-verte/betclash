<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Ce à quoi une écriture se rattache, quand elle se rattache à quelque chose
 * (doc/02-base-de-donnees.md §7). La cagnotte de départ, elle, ne référence
 * rien : elle naît de l'entrée dans la partie.
 *
 * L'amorce de la maison se rattache au **camp** et non au marché : c'est ce
 * qui permet de savoir de quel côté elle est tombée, donc de la compter dans
 * la bonne cagnotte (doc/02-base-de-donnees.md §10).
 */
enum ReferenceType: string
{
    case Market = 'market';
    case Outcome = 'outcome';
    case Bet = 'bet';
    case Duel = 'duel';
    case TeamMatch = 'team_match';
    case TeamBattle = 'team_battle';
    case Game = 'game';
    case Penalty = 'penalty';
    case Manual = 'manual';
}
