<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain\Exception;

/**
 * Un refus de constitution d'équipe, écrit pour être montré tel quel au
 * commissaire debout dans la salle (MVP-20).
 */
final class InvalidTeam extends \DomainException
{
}
