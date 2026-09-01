<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Duels laisse lire de son classement individuel
 * (doc/01-architecture.md §3.4, qui cite ce contrat en exemple).
 *
 * C'est une lecture du cache écrit à chaque verdict, jamais un recalcul :
 * l'écran ne peut donc pas montrer un classement que la base ne connaît pas.
 */
interface RankingReaderInterface
{
    /** @return list<RankedPlayer> du premier au dernier */
    public function individual(Event $event): array;
}
