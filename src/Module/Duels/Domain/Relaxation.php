<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Les contraintes que l'appariement s'autorise à relâcher quand l'effectif ne
 * suffit plus (doc/08-appariement-suisse.md §4). Jamais en silence : chaque
 * duel porte les siennes, et le commissaire les lit avant de publier le tour.
 *
 * MVP-13b (#99) avait emporté les deux crans de jeu, avec la contrainte
 * « jamais deux fois le même jeu » que le choix du jeu au niveau du tour rend
 * inutile. MVP-13d (#133) en ramène un second : un jeu ne donnant plus qu'un
 * tour, le catalogue peut dépasser le cercle, et c'est alors la paire **et** le
 * joker qui se répètent. Un duel garde la liste de ce qu'on a relâché pour lui —
 * une liste, et non un drapeau, et c'est ce qui permet au second cran d'arriver
 * sans que rien ne bouge autour, pas même une migration : la colonne est un
 * JSON de chaînes.
 */
enum Relaxation: string
{
    case Rematch = 'rematch';
    case RepeatedJoker = 'repeated_joker';

    /**
     * Ce que le commissaire lit sur l'écran de génération, au pluriel du nombre
     * de duels concernés.
     *
     * Le cercle ne laissant qu'une place vide, un tour n'a jamais qu'un joker et
     * `$duels` vaut un pour `RepeatedJoker` : la phrase s'accorde quand même,
     * plutôt que de figer un « 1 » qui ferait mentir le paramètre.
     */
    public function label(int $duels): string
    {
        return match ($this) {
            self::Rematch => \sprintf('%d duel%s entre joueurs qui se sont déjà rencontrés', $duels, $duels > 1 ? 's' : ''),
            self::RepeatedJoker => \sprintf('%d joueur%s repren%s le joker', $duels, $duels > 1 ? 's' : '', $duels > 1 ? 'nent' : 'd'),
        };
    }
}
