<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce que le vidéoprojecteur montre à la salle (MVP-18,
 * doc/07-temps-reel.md §6, doc/14-design-brief.md §2).
 *
 * Le mur n'a aucune interaction : il ne choisit pas sa vue, il l'obéit. Le
 * commissaire la pose depuis l'onglet « Écran » de son desk, et elle est
 * portée par la partie — pas par le téléphone qui l'a choisie, sans quoi un
 * vidéoprojecteur qui redémarre repartirait sur le lobby au milieu du tour 3.
 *
 * La cérémonie manque, et c'est volontaire : elle arrive avec MVP-24 (#25).
 */
enum MasterView: string
{
    case Lobby = 'lobby';
    case Round = 'round';
    case Duel = 'duel';
    case Ranking = 'ranking';

    /** Ce que le desk lit sur son bouton. */
    public function label(): string
    {
        return match ($this) {
            self::Lobby => 'Le lobby',
            self::Round => 'La grille du tour',
            self::Duel => 'Le duel en cours',
            self::Ranking => 'Le classement',
        };
    }

    /** Ce que le commissaire attend de la salle en la projetant. */
    public function hint(): string
    {
        return match ($this) {
            self::Lobby => 'Le code, le QR et qui est déjà entré.',
            self::Round => 'Tous les duels du tour, avec leurs cotes.',
            self::Duel => 'Un duel en grand, son score et son marché.',
            self::Ranking => 'Les dix premiers au classement individuel.',
        };
    }
}
