<?php

declare(strict_types=1);

namespace App\Module\Titles\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Les cinq titres viennent d'être calculés et figés (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * Les cinq d'un coup, et non un par titre : ils se calculent ensemble — le
 * champion absolu somme les rangs des quatre autres — et rien n'a de sens
 * avant que le dernier soit écrit.
 */
final readonly class TitleComputed
{
    public function __construct(
        public Uuid $eventId,
    ) {
    }
}
