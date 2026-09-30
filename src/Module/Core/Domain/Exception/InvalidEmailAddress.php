<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * L'adresse saisie à la connexion ne ressemble pas à une adresse. Le message
 * est destiné à l'organisateur, tel quel.
 */
final class InvalidEmailAddress extends \DomainException
{
}
