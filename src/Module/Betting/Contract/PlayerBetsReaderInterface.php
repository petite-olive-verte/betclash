<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Participant;

/**
 * Ce que Betting laisse lire des mises d'un joueur
 * (doc/01-architecture.md §3.4).
 *
 * Toutes : en jeu, gagnées, perdues, retirées, remboursées. Rien ne s'efface
 * du livre de comptes, et rien ne s'efface de sa relecture — un joueur doit
 * pouvoir se souvenir de ce qu'il a fait, y compris de ce qu'il a repris.
 */
interface PlayerBetsReaderInterface
{
    /** @return list<PlacedTicket> de la plus récente à la plus ancienne */
    public function betsOf(Participant $participant): array;
}
