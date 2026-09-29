<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le verdict d'un duel (doc/03-flow-partie.md §3.2).
 *
 * Il porte les deux colonnes à la fois : les **manches**, dont Betting tire le
 * camp gagnant et le gain de terrain, et les **points**, que Duels a déjà
 * figés sur le duel et que le classement relira. Chacun n'en prend que sa
 * part — les points ne franchissent jamais la frontière de Betting
 * (doc/01-architecture.md §3.4).
 *
 * Un duel **joker** nomme en plus celui de ses deux joueurs qui le tenait
 * (#135) : Betting en tire qu'il ne verse pas le gain de terrain à un joker
 * vainqueur — « ni point, ni jeton » — et le classement qu'il ne le crédite de
 * rien.
 */
final readonly class DuelSettled
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
        public Uuid $winnerId,
        public Uuid $loserId,
        public int $winnerLegs,
        public int $loserLegs,
        public int $winnerPoints,
        public int $loserPoints,
        /** Celui des deux qui tenait le joker, nul pour un duel ordinaire (#135). */
        public ?Uuid $jokerId = null,
    ) {
    }
}
