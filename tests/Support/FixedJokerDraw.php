<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Duels\Domain\JokerDraw;

/**
 * Le tirage au sort des tests fonctionnels : il ne tire rien, il prend le
 * premier candidat (#135).
 *
 * Le hasard est derrière un seam précisément pour ça. `RandomJokerDraw` ferait
 * changer le nom du joker d'une exécution à l'autre, et avec lui l'histoire des
 * rencontres : une traversée qui compte les revanches, ou qui attend qu'un
 * joueur reprenne le joker au quatrième tour, deviendrait verte ou rouge au
 * hasard. Figer le quatrième critère rend l'appariement entièrement
 * déterministe — les trois premiers, eux, sont exercés pour de bon.
 *
 * C'est aussi le comportement que le domaine tient quand on ne lui fournit
 * aucun tirage, donc rien n'est inventé ici pour les besoins du test.
 *
 * Le quatrième critère a son propre test, unitaire, avec un tirage à lui
 * (`PlayerRoundRobinTest`).
 */
final class FixedJokerDraw implements JokerDraw
{
    public function pick(array $candidates): string
    {
        return $candidates[0];
    }
}
