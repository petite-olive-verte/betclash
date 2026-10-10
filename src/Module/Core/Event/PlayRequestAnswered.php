<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le greffier a répondu à un spectateur qui voulait jouer (#264) : il le fait
 * entrer dans l'appariement, ou il le laisse dans le public.
 *
 * Personne d'autre que le téléphone du demandeur ne l'écoute : l'appariement
 * lit les joueurs au moment de générer un tour, il n'a rien à apprendre ici.
 */
final readonly class PlayRequestAnswered
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $participantId,
        public bool $admitted,
    ) {
    }
}
