<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain\Exception;

/**
 * Une étape de l'assistant a reçu quelque chose qui ne tient pas : un nom
 * vide, une fin avant le début, un programme sans phase. Le message est
 * destiné à l'organisateur, tel quel (#172).
 */
final class InvalidSetup extends \DomainException
{
}
