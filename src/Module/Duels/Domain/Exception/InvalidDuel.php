<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain\Exception;

/**
 * Un duel qu'on tente de construire ou de faire avancer contre ses règles :
 * deux fois le même joueur, saut d'état.
 */
final class InvalidDuel extends \DomainException
{
}
