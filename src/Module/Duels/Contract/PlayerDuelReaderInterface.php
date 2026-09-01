<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Core\Entity\Participant;

/**
 * Ce que Duels laisse lire aux autres modules de l'écran joueur : le duel qui
 * prend le téléphone d'un participant, et rien d'autre. Un module n'importe
 * d'un autre que ses évènements et ses contrats
 * (doc/01-architecture.md §3.4) — l'écran de la partie affiche « ton duel »
 * sans rien savoir des tours ni des manches.
 */
interface PlayerDuelReaderInterface
{
    /** Rien à afficher tant que ce joueur n'a pas de duel à son nom. */
    public function duelOf(Participant $participant): ?PlayerDuel;
}
