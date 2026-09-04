<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le coup d'envoi d'un match : Betting ferme son guichet
 * (doc/06-paris-et-cotes.md §2). C'est la première manche saisie qui le lève.
 */
final readonly class TeamMatchStarted
{
    public function __construct(
        public Uuid $teamMatchId,
        public Uuid $eventId,
    ) {
    }
}
