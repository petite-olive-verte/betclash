<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un tour vient d'être publié : ses duels sont annoncés, la salle peut les
 * lire (doc/01-architecture.md §3).
 */
final readonly class RoundPublished
{
    public function __construct(
        public Uuid $roundId,
        public Uuid $eventId,
        public int $number,
    ) {
    }
}
