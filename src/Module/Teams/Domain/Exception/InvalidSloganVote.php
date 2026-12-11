<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain\Exception;

/**
 * Un bulletin du vote du slogan refusé (#280). Son message est écrit pour
 * être montré tel quel au votant.
 */
final class InvalidSloganVote extends \DomainException
{
}
