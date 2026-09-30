<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain\Exception;

/**
 * Un tour d'équipes qui ne se génère pas, ou ne se publie pas (#148).
 *
 * Comme `Duels\Domain\Exception\InvalidRound`, c'est une situation de salle :
 * la phase du dimanche n'est pas ouverte, il manque des équipes, le jeu a déjà
 * été joué. Le message est écrit pour être montré tel quel au commissaire.
 */
final class InvalidTeamRound extends \DomainException
{
}
