<?php

declare(strict_types=1);

namespace App\Module\Duels\Twig;

use App\Module\Duels\Domain\JokerMention;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Le camp d'un duel, tel qu'un écran le nomme : « Alice », ou « Bob (joker) »
 * pour celui qui tient le joker (#135).
 *
 * Cinq écrans lisent la même convention — la grille, « ton duel », le mur,
 * l'aperçu et la saisie du desk — et c'est pour ça qu'elle est une fonction
 * plutôt qu'un `if` recopié cinq fois.
 */
final class JokerExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('camp', JokerMention::of(...)),
        ];
    }
}
