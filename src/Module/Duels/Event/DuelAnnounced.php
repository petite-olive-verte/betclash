<?php

declare(strict_types=1);

namespace App\Module\Duels\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un duel est annoncé : c'est le signal qui ouvre son marché
 * (doc/03-flow-partie.md §3.1).
 *
 * L'évènement **porte les pseudos** plutôt que de laisser Betting les lire :
 * un module ne traverse pas la frontière d'un autre, même pour un libellé
 * (doc/01-architecture.md §3.4). Ce sont eux qui deviennent les deux camps.
 *
 * Un duel joker s'annonce comme un autre depuis #135 : il a deux camps, donc
 * un marché, et l'annonce dit lequel des deux tient le joker.
 */
final readonly class DuelAnnounced
{
    public function __construct(
        public Uuid $duelId,
        public Uuid $eventId,
        public Uuid $participantAId,
        public string $nicknameA,
        public Uuid $participantBId,
        public string $nicknameB,
        /**
         * Celui des deux camps qui tient le joker, quand ce duel en a un
         * (#135) : Betting s'en sert pour le libeller, rien de plus.
         */
        public ?Uuid $jokerId,
        /** Le jeu du tour ouvre-t-il des paris ? (#276) */
        public bool $opensBets,
    ) {
    }
}
