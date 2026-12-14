<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Contract\SloganReaderInterface;
use App\Module\Teams\Contract\TeamSlogan;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamRepository;

final readonly class SloganBoard implements SloganReaderInterface
{
    public function __construct(private TeamRepository $teams)
    {
    }

    public function slogans(Event $event): array
    {
        return \array_map(
            static fn (Team $team): TeamSlogan => new TeamSlogan($team->getId()->toRfc4122(), $team->getName(), $team->getSeed(), $team->getSlogan()),
            $this->teams->ofEvent($event),
        );
    }
}
