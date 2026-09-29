<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Un des deux camps d'un duel (#135).
 *
 * Il n'existe que pour dire **lequel des deux tient le joker** : un duel joker
 * est un duel comme un autre, à ceci près qu'un de ses camps joue sans enjeu.
 * La marque vit sur le duel plutôt que sur le participant — le rôle dure le
 * temps d'un duel, et le même joueur joue le sien dans le même tour.
 */
enum DuelSide: string
{
    case A = 'a';
    case B = 'b';
}
