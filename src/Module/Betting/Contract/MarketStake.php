<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

/**
 * Une mise du bandeau de l'écran maître (MVP-18).
 *
 * C'est tout le feed du MVP : doc/13-tickets.md §1 coupe le feed riche — gros
 * coups, mises sur l'outsider, gains nominatifs — et le remplace par « les 5
 * dernières mises sur l'écran maître ».
 *
 * Une mise est un **fait public** : qui a posé combien, sur qui. Le solde du
 * parieur, son plafond et son ticket restent sur son canal privé, où le mur
 * n'est jamais abonné (doc/07-temps-reel.md §4).
 */
final readonly class MarketStake
{
    public function __construct(
        public string $nickname,
        public string $avatar,
        public string $camp,
        public int $amount,
        /** Quand elle est tombée : le fil « Sur ce duel » du téléphone dit « il y a 2 min » (#162). */
        public ?\DateTimeImmutable $placedAt = null,
    ) {
    }
}
