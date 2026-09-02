<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le programme avance d'une tranche (doc/03-flow-partie.md §2).
 *
 * Les phases sont strictement séquentielles : celle qui se ferme laisse
 * tomber ce qu'elle n'a pas fini — un duel non joué, un marché encore ouvert —
 * et celle qui s'ouvre déclenche ce qu'elle porte. Chaque module écoute ce
 * qui le concerne ; Core ne va rien annuler chez personne.
 *
 * Au lancement de la partie, `previousPhaseId` est nul : rien ne se ferme.
 */
final readonly class EventPhaseChanged
{
    public function __construct(
        public Uuid $eventId,
        public ?Uuid $previousPhaseId,
        public ?Uuid $nextPhaseId,
    ) {
    }
}
