<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Les données d'appariement ne tiennent pas debout : deux fois le même joueur,
 * un jeu sans terrain, un identifiant vide.
 */
final class InvalidPairingInput extends \InvalidArgumentException
{
}
