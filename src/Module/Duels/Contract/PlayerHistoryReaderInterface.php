<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Core\Entity\Participant;

/**
 * Ce que Duels laisse lire de l'histoire d'un joueur
 * (doc/01-architecture.md §3.4).
 *
 * Tous ses duels, y compris celui qui n'est pas encore joué : la fiche
 * « Moi » se lit à tout moment du week-end, et une ligne « à venir » vaut
 * mieux qu'une liste qui se remplit par surprise.
 */
interface PlayerHistoryReaderInterface
{
    /** @return list<PlayedDuel> du plus récent au plus ancien */
    public function historyOf(Participant $participant): array;
}
