<?php

declare(strict_types=1);

namespace App\Module\Betting\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un parieur a repris ses jetons avant le coup d'envoi : la cagnotte du camp
 * a maigri, donc les cotes ont bougé (doc/06-paris-et-cotes.md §6).
 */
final readonly class BetWithdrawn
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
