<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un match annulé rend ses mises, entières
 * (doc/06-paris-et-cotes.md §7). Le motif voyage avec l'annonce : c'est lui
 * qu'on lit ensuite sur la ligne du livre, à côté du remboursement.
 */
final readonly class TeamMatchCancelled
{
    public function __construct(
        public Uuid $teamMatchId,
        public Uuid $eventId,
        public string $reason,
    ) {
    }
}
