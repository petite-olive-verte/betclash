<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain\Exception;

/**
 * Un match d'équipe qu'on demande à faire ce qu'il ne peut pas faire : une
 * manche sur un match réglé, un verdict sur un match qui n'est pas joué, une
 * annulation sans motif.
 *
 * Comme `Duels\Domain\Exception\InvalidDuel`, c'est un `DomainException` :
 * il signale un appelant fautif, pas une règle du jeu opposée à un joueur.
 */
final class InvalidTeamMatch extends \DomainException
{
}
