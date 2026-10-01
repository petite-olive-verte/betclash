<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un joueur a dit « je suis là » pour son duel (#185) : le greffier le voit
 * sur sa liste, et le téléphone du joueur le confirme.
 */
final readonly class PlayerCheckedIn
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
        public Uuid $participantId,
    ) {
    }
}
