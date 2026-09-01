<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Duels laisse lire de sa grille (doc/01-architecture.md §3.4).
 *
 * Tous les tours publiés, du plus récent au plus ancien : le précédent est la
 * liste du greffier, qui les charge tous pour la même raison — un week-end
 * tient en une vingtaine de lignes, et le tour d'avant est celui qu'on relit
 * quand un score est contesté.
 */
interface RoundGridReaderInterface
{
    /** @return list<GridRound> du tour le plus récent au plus ancien */
    public function grid(Event $event): array;
}
