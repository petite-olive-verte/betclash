<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Qui fait le catalogue, à l'étape 4 de l'assistant (#173).
 *
 * Il ne se stocke pas : il se lit sur la partie. Un programme qui compte un
 * vote du meilleur jeu, c'est que les joueurs proposent ; sans vote, c'est
 * l'organisateur qui choisit la liste, et il n'y a pas de titre de meilleur
 * créateur à décerner.
 */
enum GamesMode: string
{
    case Players = 'players';
    case Organizer = 'organizer';

    public function label(): string
    {
        return match ($this) {
            self::Players => 'Les joueurs proposent et votent',
            self::Organizer => 'Je choisis la liste',
        };
    }

    public function detail(): string
    {
        return match ($this) {
            self::Players => 'Un jeu par joueur · vote du meilleur jeu',
            self::Organizer => 'Pas de vote, pas de titre de créateur',
        };
    }
}
