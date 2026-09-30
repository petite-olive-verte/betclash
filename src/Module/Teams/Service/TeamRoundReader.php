<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Contract\TeamRoundReaderInterface;
use App\Module\Teams\Repository\TeamRoundRepository;

/**
 * La lecture des tours d'équipes, réduite à ce que les autres modules en
 * demandent (#148).
 */
final readonly class TeamRoundReader implements TeamRoundReaderInterface
{
    public function __construct(private TeamRoundRepository $rounds)
    {
    }

    public function hasPublishedRound(Event $event): bool
    {
        return $this->rounds->lastNumber($event) > 0;
    }
}
