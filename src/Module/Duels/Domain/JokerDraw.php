<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le tirage au sort qui départage les derniers candidats au joker (#135).
 *
 * C'est le quatrième et dernier critère de nomination : quand la charge et
 * l'adversaire neuf ont laissé plusieurs noms, personne ne doit être désigné
 * d'avance — surtout pas par l'ordre d'arrivée, qui donnerait les huit jokers
 * du samedi aux huit premiers entrés dans la salle.
 *
 * L'interface existe pour que le hasard reste **dehors** : `PlayerRoundRobin`
 * ne connaît ni horloge ni aléa, et c'est `Duels\Service\RandomJokerDraw` qui
 * les apporte. Un tirage figé rend la nomination reproductible en test.
 */
interface JokerDraw
{
    /**
     * Un nom parmi ceux que les critères n'ont pas su départager. La liste
     * n'est jamais vide, et le nom rendu en fait partie.
     *
     * @param list<string> $candidates
     */
    public function pick(array $candidates): string;
}
