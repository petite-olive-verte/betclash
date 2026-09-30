<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les règles proposées pour une partie ne tiennent pas debout : un barème
 * incomplet, un plafond de mise impossible. Le message est destiné à
 * l'organisateur, tel quel (#171).
 */
final class InvalidRules extends \DomainException
{
}
