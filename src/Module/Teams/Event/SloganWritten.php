<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le slogan d'une équipe vient d'être écrit ou corrigé (#279) : le mur coche
 * l'équipe. Le texte ne voyage pas : il ne se montre pas avant le vote.
 */
final readonly class SloganWritten
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $teamId,
    ) {
    }
}
