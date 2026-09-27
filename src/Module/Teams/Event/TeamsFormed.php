<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Les équipes viennent d'être posées (MVP-18b, #97) : le dimanche a ses camps,
 * et la salle veut les voir.
 *
 * C'est le frère cadet de `TeamsComposed`, et il dit moins de choses, exprès.
 * `TeamsComposed` dit « la composition a bougé » — posée, ou un joueur affecté
 * — et sert à **repeindre** le mur. Celui-ci dit « elles n'existaient pas, elles
 * existent », une fois par partie, et sert à lui faire **changer de vue** : sans
 * cette distinction, sortir un absent d'une équipe à 15 h arracherait le mur au
 * match en cours.
 *
 * Le même partage qu'entre `DuelStarted` et `LegRecorded` chez Duels : un fait
 * pour le coup d'envoi, un fait pour chaque mouvement.
 */
final readonly class TeamsFormed
{
    public function __construct(public Uuid $eventId)
    {
    }
}
