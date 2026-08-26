<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Des jetons viennent d'entrer dans une cagnotte : les cotes du marché ont
 * bougé pour tout le monde (doc/06-paris-et-cotes.md §5).
 */
final readonly class BetPlaced
{
    public function __construct(
        public Uuid $betId,
        public Uuid $marketId,
        public Uuid $eventId,
        public Uuid $outcomeId,
        public Uuid $participantId,
        public int $amount,
    ) {
    }
}
