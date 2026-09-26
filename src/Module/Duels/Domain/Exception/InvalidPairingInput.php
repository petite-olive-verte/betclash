<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Les données d'appariement ne tiennent pas debout : le même joueur figure deux
 * fois au classement.
 */
final class InvalidPairingInput extends \InvalidArgumentException
{
}
