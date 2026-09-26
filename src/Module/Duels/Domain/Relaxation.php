<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Les contraintes que l'appariement s'autorise à relâcher quand l'effectif ne
 * suffit plus (doc/08-appariement-suisse.md §4). Jamais en silence : chaque
 * duel porte les siennes, et le commissaire les lit avant de publier le tour.
 *
 * Depuis MVP-13b (#99), il n'en reste qu'une : les deux crans de jeu sont
 * partis avec la contrainte « jamais deux fois le même jeu », que le choix du
 * jeu au niveau du tour rend inutile. Un duel garde la liste de ce qu'on a
 * relâché pour lui — une liste, et non un drapeau, parce que c'est elle qui
 * voyage en base et que le jour où un second cran arrive, rien ne bouge autour.
 */
enum Relaxation: string
{
    case Rematch = 'rematch';

    /** Ce que le commissaire lit sur l'écran de génération, au pluriel du nombre de duels. */
    public function label(int $duels): string
    {
        return match ($this) {
            self::Rematch => \sprintf('%d duel%s entre joueurs qui se sont déjà rencontrés', $duels, $duels > 1 ? 's' : ''),
        };
    }
}
