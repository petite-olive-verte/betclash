<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Une bataille ne se jouera pas (#278) : la phase s'est fermée sans survivant.
 * Pas de marché à rendre ; le mur et les téléphones se repeignent.
 */
final readonly class TeamBattleCancelled
{
    public function __construct(
        public Uuid $teamBattleId,
        public Uuid $eventId,
        public string $reason,
    ) {
    }
}
