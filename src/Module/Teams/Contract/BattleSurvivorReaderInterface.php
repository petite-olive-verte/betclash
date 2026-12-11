<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Qui a survécu aux batailles d'une partie (#278) : la cérémonie en tire le
 * gagnant des gagnants (#281) sans lire les entités du module Teams.
 */
interface BattleSurvivorReaderInterface
{
    /**
     * Les survivants des batailles réglées, la dernière désignée en tête.
     *
     * @return list<BattleSurvivor>
     */
    public function survivors(Event $event): array;
}
