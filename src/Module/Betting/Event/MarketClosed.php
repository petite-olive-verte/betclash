<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le coup d'envoi : les cotes sont figées, plus personne ne mise.
 */
final readonly class MarketClosed
{
    public function __construct(
        public Uuid $marketId,
        public Uuid $eventId,
    ) {
    }
}
