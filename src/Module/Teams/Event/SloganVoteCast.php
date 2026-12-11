<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un bulletin du vote du slogan vient d'être déposé ou réécrit (#280) : le
 * mur recompte les votants. Rien de ce qu'il dit ne voyage.
 */
final readonly class SloganVoteCast
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $phaseId,
    ) {
    }
}
