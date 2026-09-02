<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un participant a déclaré forfait (MVP-19, doc/03-flow-partie.md §3).
 *
 * Le pseudo voyage avec : c'est lui qui s'écrit dans le motif d'annulation de
 * ses duels, et Duels n'a pas à retraverser la frontière pour le lire
 * (doc/01-architecture.md §3.4).
 */
final readonly class ParticipantWithdrawn
{
    public function __construct(
        public Uuid $participantId,
        public Uuid $eventId,
        public string $nickname,
    ) {
    }
}
