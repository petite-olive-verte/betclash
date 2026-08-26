<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use App\Module\Core\Domain\ParticipantRole;
use Symfony\Component\Uid\Uuid;

/**
 * Quelqu'un vient d'entrer dans la partie. C'est cet évènement que le module
 * Betting écoutera pour créditer la cagnotte de départ (MVP-07).
 */
final readonly class ParticipantJoined
{
    public function __construct(
        public Uuid $participantId,
        public Uuid $eventId,
        public ParticipantRole $role,
    ) {
    }
}
