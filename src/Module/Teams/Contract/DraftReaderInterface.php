<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Le draft des capitaines tel que Core peut le lire (#193), pour annoncer sur
 * l'écran du joueur que le draft est ouvert.
 */
interface DraftReaderInterface
{
    /** Le tour en cours, ou `null` quand il n'y a pas de draft ouvert. */
    public function turn(Event $event): ?DraftTurn;
}
