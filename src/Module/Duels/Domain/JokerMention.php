<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Comment un écran nomme le camp qui tient le joker (#135).
 *
 * « Bob (joker) », et non « le joker » : le camp porte un vrai joueur, la salle
 * parie sur lui, et le greffier doit lire lequel des deux boutons il presse.
 * Le pseudo passe donc devant, la mention derrière.
 *
 * La convention vit ici pour n'être écrite qu'une fois : la grille, l'écran du
 * joueur, le mur, l'aperçu et la saisie du desk la lisent tous par la fonction
 * Twig `camp()`.
 *
 * Betting a la sienne, et ce n'est pas un doublon : ce module **fige** le
 * libellé de son camp à l'ouverture du marché, pour que la salle relise plus
 * tard le nom sous lequel elle a misé (doc/01-architecture.md §3.4). Ici, la
 * mention est calculée au rendu, et un module ne traverse pas l'autre.
 */
final class JokerMention
{
    private function __construct()
    {
    }

    /** Le pseudo, et la mention pour celui qui tient le joker. */
    public static function of(string $nickname, bool $holdsJoker): string
    {
        return $holdsJoker ? \sprintf('%s (joker)', $nickname) : $nickname;
    }
}
