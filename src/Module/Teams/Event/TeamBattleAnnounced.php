<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Une bataille vient d'être publiée (#278) : toutes les équipes vont jouer
 * ensemble. Le mur la montre ; aucun marché ne s'ouvre.
 */
final readonly class TeamBattleAnnounced
{
    public function __construct(
        public Uuid $teamBattleId,
        public Uuid $eventId,
    ) {
    }
}
