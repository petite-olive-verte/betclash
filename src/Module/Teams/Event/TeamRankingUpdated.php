<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le classement par équipe vient d'être réécrit (MVP-21).
 *
 * Comme `IndividualRankingUpdated` côté duels, il est levé **après**
 * l'écriture : c'est lui, et non le verdict du match, qui fait repeindre le
 * mur — l'ordre des handlers n'étant garanti par rien, écouter le verdict
 * risquerait de projeter le classement d'avant.
 */
final readonly class TeamRankingUpdated
{
    public function __construct(public Uuid $eventId)
    {
    }
}
