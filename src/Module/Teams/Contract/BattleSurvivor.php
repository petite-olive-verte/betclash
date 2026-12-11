<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Le survivant d'une bataille réglée (#278), tel que la cérémonie le couronne
 * « Gagnant des gagnants » (#281) : le joueur, son équipe, le jeu.
 */
final readonly class BattleSurvivor
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public string $teamId,
        public string $teamName,
        public string $gameId,
    ) {
    }
}
