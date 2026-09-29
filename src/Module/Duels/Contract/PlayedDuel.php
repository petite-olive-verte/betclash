<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Un duel de mon histoire, tourné de mon côté (MVP-17, artboard « Joueur ·
 * Moi » — « T3 · vs Alice · gagné 3–1 · +3 pts »). L'artboard dit encore 2–1,
 * l'édition se jouant en 3 manches gagnantes depuis #134 ; il sera ré-exporté.
 *
 * Les points y sont, parce que c'est ce qui explique mon rang : la fiche
 * « Moi » n'a d'intérêt que si la somme de ses lignes tombe juste. Et c'est
 * pour ça que le joker s'y lit (#135) : la ligne d'un duel que je tenais
 * affiche 0 pt, et sans la mention la somme aurait l'air fausse.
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
        /** Je tenais le joker sur ce duel : il ne compte pas pour moi (#135). */
        public bool $holdsJoker = false,
        /** Mon adversaire tenait le joker : ce duel ne comptait que pour moi (#135). */
        public bool $opponentHoldsJoker = false,
    ) {
    }
}
