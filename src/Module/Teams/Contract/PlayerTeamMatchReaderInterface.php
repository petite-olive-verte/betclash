<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Participant;

/**
 * Ce que Teams laisse lire au téléphone du dimanche (MVP-22,
 * doc/01-architecture.md §3.4).
 *
 * Le pendant de `Duels\Contract\PlayerDuelReaderInterface` : une seule
 * lecture, tournée du côté de qui la demande. L'écran de la partie affiche
 * « ton match » ou « tu es public » sans rien savoir des tours d'équipes ni des
 * manches.
 */
interface PlayerTeamMatchReaderInterface
{
    /**
     * Le match que ce téléphone regarde, s'il y en a un.
     *
     * `null` hors de la phase des matchs d'équipe : le dimanche ne déborde pas
     * sur le vote ni sur la cérémonie, dont l'écran du joueur a besoin
     * (doc/04-flow-utilisateurs.md §3.2).
     */
    public function matchOf(Participant $participant): ?PlayerTeamMatch;
}
