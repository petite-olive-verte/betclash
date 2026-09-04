<?php

declare(strict_types=1);

namespace App\Module\Games\Domain\Exception;

/**
 * Un bulletin que le scrutin ne peut pas recevoir (MVP-23).
 */
final class InvalidBallot extends \DomainException
{
}
