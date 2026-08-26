<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Les phases sont strictement séquentielles : une seule est active à la fois.
 */
enum PhaseStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Closed = 'closed';
}
