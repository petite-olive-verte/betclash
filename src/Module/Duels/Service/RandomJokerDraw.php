<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Duels\Domain\JokerDraw;
use Random\Randomizer;

/**
 * Le tirage au sort du joker, avec le hasard du système (#135).
 *
 * Il est ici, et non dans `Domain/`, parce que le domaine ne connaît ni
 * horloge ni aléa (doc/01-architecture.md §3.3). C'est le quatrième critère de
 * nomination, celui qui s'applique quand la charge et l'adversaire neuf n'ont
 * pas suffi : l'ordre d'arrivée donnerait les huit jokers du samedi aux huit
 * premiers entrés dans la salle.
 *
 * Il ne tire qu'au moment où le commissaire **génère** le tour. L'aperçu garde
 * ensuite le nom tiré jusqu'à la publication : recharger la page ne redistribue
 * rien, régénérer le tour, si.
 */
final readonly class RandomJokerDraw implements JokerDraw
{
    public function __construct(private Randomizer $randomizer = new Randomizer())
    {
    }

    public function pick(array $candidates): string
    {
        return $candidates[$this->randomizer->getInt(0, \count($candidates) - 1)];
    }
}
