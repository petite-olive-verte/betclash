<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le classement individuel vient d'être réécrit (doc/01-architecture.md §2).
 *
 * Il ne porte que l'édition : le classement se relit entier, jamais par
 * différence, et l'annoncer ligne par ligne mentirait sur ce qui a bougé — un
 * seul verdict déplace le Buchholz de la moitié de la salle.
 *
 * C'est aussi ce qui met de l'ordre dans la chaîne : la diffusion Mercure
 * écoute **cet** évènement, pas `DuelSettled`, donc elle ne peut pas partir
 * avant que le cache soit écrit.
 */
final readonly class IndividualRankingUpdated
{
    public function __construct(
        public Uuid $eventId,
    ) {
    }
}
