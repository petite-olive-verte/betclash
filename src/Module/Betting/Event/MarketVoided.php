<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le marché est annulé et les mises rendues : égalité, forfait, blessure,
 * match arrangé. Le motif est ce que lira le joueur remboursé.
 */
final readonly class MarketVoided
{
    public function __construct(
        public Uuid $marketId,
        public Uuid $eventId,
        public string $reason,
        public int $totalRefunded,
    ) {
    }
}
