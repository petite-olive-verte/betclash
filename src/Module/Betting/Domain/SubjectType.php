<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Ce qu'un marché prend pour sujet : un duel du samedi ou un match d'équipe du
 * dimanche. Betting ne connaît ces deux-là que par leur identifiant — pas
 * d'association Doctrine vers un autre module (doc/01-architecture.md §3.4).
 */
enum SubjectType: string
{
    case Duel = 'duel';
    case TeamMatch = 'team_match';
}
