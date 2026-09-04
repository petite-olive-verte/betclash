<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Teams laisse lire de ses équipes (doc/01-architecture.md §3.4).
 *
 * Il existe parce que `Core\Service\MasterScreen` compose le mur et n'a pas le
 * droit de toucher aux entités d'un autre module. Qu'il serve aussi MVP-21 est
 * un effet, pas une raison.
 */
interface TeamReaderInterface
{
    /** @return list<ComposedTeam> par rang de capitaine */
    public function teams(Event $event): array;

    /**
     * Les joueurs composables qu'aucune équipe n'a pris : le bandeau
     * « restants » de l'artboard, et le compte que le commissaire regarde
     * avant de passer à la suite.
     *
     * @return list<TeamPlayer>
     */
    public function unassigned(Event $event): array;
}
