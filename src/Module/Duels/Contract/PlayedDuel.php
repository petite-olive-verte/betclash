<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Un duel de mon histoire, tourné de mon côté (MVP-17, artboard « Joueur ·
 * Moi » — « T3 · vs Alice · gagné 2–1 · +3 pts »).
 *
 * Les points y sont, parce que c'est ce qui explique mon rang : la fiche
 * « Moi » n'a d'intérêt que si la somme de ses lignes tombe juste.
 */
final readonly class PlayedDuel
{
    public function __construct(
        public int $round,
        public DuelStatus $status,
        public ?string $opponent,
        public int $legs,
        public int $opponentLegs,
        public int $points,
        public bool $won,
    ) {
    }
}
