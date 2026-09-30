<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Teams laisse lire de ses tours d'équipes (#148).
 *
 * Games en a besoin pour fermer le catalogue d'équipe : un jeu s'ajoute le
 * dimanche tant qu'aucun tour d'équipes n'est publié. Un module n'importe d'un
 * autre que ses évènements et ses contrats (doc/01-architecture.md §3.4).
 */
interface TeamRoundReaderInterface
{
    /** Un tour d'équipes a-t-il déjà été publié dans cette partie ? */
    public function hasPublishedRound(Event $event): bool;
}
