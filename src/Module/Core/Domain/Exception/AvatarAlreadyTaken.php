<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Exception;

/**
 * Quelqu'un porte déjà cet avatar dans la partie : chacun a le sien, pour
 * qu'on se reconnaisse d'un coup d'œil au mur et dans les classements.
 */
final class AvatarAlreadyTaken extends \DomainException
{
}
