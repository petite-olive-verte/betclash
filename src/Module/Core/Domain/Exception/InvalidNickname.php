<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Le pseudo saisi n'est pas acceptable : trop court, trop long, illisible ou
 * réservé. Le message est destiné au joueur, tel quel.
 */
final class InvalidNickname extends \DomainException
{
}
