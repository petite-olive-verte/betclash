<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Le match que Teams propose au mur (MVP-22, doc/01-architecture.md §3.4).
 *
 * Le pendant de `Duels\Contract\ProjectedDuelReaderInterface`, à une chose
 * près : il n'y a rien à épingler. Quinze duels se jouent en même temps, un
 * seul match d'équipe (doc/12-glossaire.md) — l'élection n'a donc pas
 * d'arbitrage à recevoir du desk, et le mur suit le match du moment.
 */
interface ProjectedTeamMatchReaderInterface
{
    /** `null` quand aucun match n'est projetable. */
    public function projected(Event $event): ?ProjectedTeamMatch;
}
