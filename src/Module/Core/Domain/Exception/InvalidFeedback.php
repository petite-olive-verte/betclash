<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Le retour saisi ne peut pas partir tel quel (#249). Le message est destiné
 * au joueur, tel quel.
 */
final class InvalidFeedback extends \DomainException
{
}
