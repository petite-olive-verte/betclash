<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le score d'un duel vient de bouger : une manche est tombée, ou le greffier
 * vient de reprendre la dernière (MVP-14, MVP-16).
 *
 * `DuelStarted` et `DuelSettled` ne suffisent pas à tenir un score en direct :
 * ils ne parlent que de la première manche et de la dernière. Entre les deux,
 * un 1–1 n'annoncerait rien, et les deux téléphones resteraient sur un score
 * périmé jusqu'au verdict.
 *
 * Il part **après** le verdict quand la manche décide : ce qui l'écoute lit
 * donc un duel déjà réglé, points figés.
 */
final readonly class LegRecorded
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
    ) {
    }
}
