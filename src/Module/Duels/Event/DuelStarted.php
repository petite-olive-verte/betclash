<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * La première manche est tombée : le duel se joue, et le guichet doit fermer
 * (doc/03-flow-partie.md §3.1, doc/06-paris-et-cotes.md §2).
 *
 * C'est le seul sens qui traverse la frontière : Duels dit que le duel a
 * démarré, Betting en tire ce qui le regarde. Duels ne sait pas qu'il existe
 * un marché, et n'a pas à le savoir.
 */
final readonly class DuelStarted
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
    ) {
    }
}
