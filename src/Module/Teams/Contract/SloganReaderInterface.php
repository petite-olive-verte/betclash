<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Les slogans des équipes (#279), pour le mur et le guide du desk.
 */
interface SloganReaderInterface
{
    /** @return list<TeamSlogan> par rang d'équipe */
    public function slogans(Event $event): array;
}
