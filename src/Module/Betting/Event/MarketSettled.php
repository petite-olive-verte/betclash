<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * La cagnotte est distribuée. Seul le classement **parieurs** a le droit
 * d'écouter cet évènement : la cagnotte ne remplit jamais le terrain
 * (doc/01-architecture.md §1, doc/06-paris-et-cotes.md §11).
 */
final readonly class MarketSettled
{
    public function __construct(
        public Uuid $marketId,
        public Uuid $eventId,
        public Uuid $winningOutcomeId,
        public int $totalPaid,
    ) {
    }
}
