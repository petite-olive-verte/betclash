<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Le mot de passe commissaire choisi est trop court pour résister à la salle
 * (ADR-049). Le message est destiné à l'organisateur, tel quel.
 */
final class InvalidStaffPassword extends \DomainException
{
}
