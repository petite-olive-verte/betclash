<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le desk a ouvert les paris d'un match au mur (#294) : Betting ouvre son
 * marché `winner`, avec l'amorce de la maison sur chaque camp
 * (doc/06-paris-et-cotes.md §1), le mur passe sur ce match et les
 * téléphones reçoivent l'appel à parier.
 *
 * Les deux camps voyagent **dans** l'évènement, avec leur nom : Betting ne va
 * rien chercher chez Teams, exactement comme `DuelAnnounced` emporte les
 * pseudos des deux joueurs.
 */
final readonly class TeamMatchBetsOpened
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
