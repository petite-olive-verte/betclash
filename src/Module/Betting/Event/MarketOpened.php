<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un marché vient d'ouvrir, amorce posée : les mises sont acceptées.
 */
final readonly class MarketOpened
{
    public function __construct(
        public Uuid $marketId,
        public Uuid $eventId,
    ) {
    }
}
