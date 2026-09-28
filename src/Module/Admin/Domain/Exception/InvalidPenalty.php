<?php

declare(strict_types=1);

namespace App\Module\Admin\Domain\Exception;

/** Une sanction que le commissaire ne peut pas poser telle quelle. */
final class InvalidPenalty extends \DomainException
{
}
