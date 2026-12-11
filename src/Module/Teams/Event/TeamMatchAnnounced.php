<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un match d'équipe est posé : Betting ouvre son marché `winner`, avec
 * l'amorce de la maison sur chaque camp (doc/06-paris-et-cotes.md §1).
 *
 * Les deux camps voyagent **dans** l'évènement, avec leur nom : Betting ne va
 * rien chercher chez Teams, exactement comme `DuelAnnounced` emporte les
 * pseudos des deux joueurs. C'est aussi ce qui garde le marché lisible si une
 * équipe changeait de nom plus tard.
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
        /** Le jeu du match ouvre-t-il des paris ? (#276) */
        public bool $opensBets,
    ) {
    }
}
