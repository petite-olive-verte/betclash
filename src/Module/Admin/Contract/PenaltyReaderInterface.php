<?php

declare(strict_types=1);

namespace App\Module\Admin\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce qu'Admin laisse lire de ses sanctions (doc/02-base-de-donnees.md, qui
 * nomme ce contrat pour le classement individuel).
 *
 * Duels s'en sert pour retrancher les points au classement : les sanctions
 * n'entrent pas chez lui, et son calcul ne connaît qu'un nombre par joueur.
 */
interface PenaltyReaderInterface
{
    /** @return array<string, int> identifiant du sanctionné => points retirés, négatifs */
    public function pointsByParticipant(Event $event): array;
}
