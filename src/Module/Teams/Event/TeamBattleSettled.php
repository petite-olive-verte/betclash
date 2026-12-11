<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le survivant d'une bataille est désigné (#278) : son équipe gagne. Teams
 * recalcule le classement, Betting verse la prime de l'équipe, le mur montre
 * le survivant. Le titre « Gagnant des gagnants » le retient (#281).
 */
final readonly class TeamBattleSettled
{
    public function __construct(
        public Uuid $teamBattleId,
        public Uuid $eventId,
        public Uuid $survivorId,
        public string $survivorNickname,
        public Uuid $winnerTeamId,
        public string $winnerName,
    ) {
    }
}
