<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un match d'équipe est posé, à la publication de son tour : les téléphones
 * l'apprennent. Son marché n'ouvre qu'au moment des paris
 * (`TeamMatchBetsOpened`, #294).
 */
final readonly class TeamMatchAnnounced
{
    public function __construct(
        public Uuid $teamMatchId,
        public Uuid $eventId,
        public Uuid $teamAId,
        public string $nameA,
        public Uuid $teamBId,
        public string $nameB,
    ) {
    }
}
