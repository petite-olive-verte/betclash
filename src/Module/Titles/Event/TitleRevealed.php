<?php

declare(strict_types=1);

namespace App\Module\Titles\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le commissaire vient de découvrir un titre devant la salle (MVP-24,
 * doc/03-flow-partie.md §8).
 *
 * Il ne porte que l'édition et le titre : la cérémonie se relit entière à
 * chaque révélation, puisque le mur montre aussi ceux déjà décernés.
 */
final readonly class TitleRevealed
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $titleId,
    ) {
    }
}
