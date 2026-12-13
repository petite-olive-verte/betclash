<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Les quatre titres des Jeux de Noël Lyve, dans l'ordre de la cérémonie
 * (#281, #298) : l'assistant les pose à la création, et la partie de test
 * les prend ici.
 */
final class ChristmasTitles
{
    /** @var list<string> */
    public const array KEYS = ['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'];
}
