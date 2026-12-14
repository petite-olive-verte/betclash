<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le score d'un match d'équipe a bougé : une manche saisie ou reprise
 * (MVP-21), ou les totaux d'un match aux points (#277).
 *
 * Il dit « le score a bougé », rien de plus : ni qui a gagné, ni si le match
 * est fini. C'est le pendant de `Duels\Event\LegRecorded`, et il sert la même
 * chose — tenir le score en direct sur les écrans qui suivent ce match.
 */
final readonly class TeamMatchScoreChanged
{
    public function __construct(
        public Uuid $teamMatchId,
        public Uuid $eventId,
    ) {
    }
}
