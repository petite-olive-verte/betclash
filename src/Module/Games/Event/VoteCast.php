<?php

declare(strict_types=1);

namespace App\Module\Games\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un bulletin vient d'être déposé, ou refait (doc/01-architecture.md §3.4).
 *
 * Personne ne l'écoute encore, et c'est prévu : un évènement de domaine peut
 * n'intéresser personne, le module qui l'écoutera n'est pas écrit
 * (`config/packages/messenger.yaml`). Il porte le **compte** des jeux classés
 * et non le bulletin lui-même : ce que chacun a voté ne sort pas de l'urne
 * avant le dépouillement.
 */
final readonly class VoteCast
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $phaseId,
        public Uuid $voterId,
        public int $games,
    ) {
    }
}
