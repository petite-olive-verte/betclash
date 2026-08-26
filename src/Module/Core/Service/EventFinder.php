<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;

/**
 * Retrouve la partie derrière un code. Un code mal formé, inconnu ou fermé
 * donnent la même réponse — « code inconnu » — pour ne rien apprendre à qui
 * essaie des codes au hasard (doc/05-flow-invitation.md §2).
 */
final readonly class EventFinder
{
    public function __construct(private EventRepository $events)
    {
    }

    public function joinable(string $rawCode): ?Event
    {
        try {
            $code = JoinCode::fromString($rawCode);
        } catch (InvalidJoinCode) {
            return null;
        }

        $event = $this->events->findOneByJoinCode($code);

        if (null === $event) {
            return null;
        }

        // Une partie lancée accepte encore les retardataires ; une partie en
        // préparation, finie ou archivée, non.
        return \in_array($event->getStatus(), [EventStatus::Open, EventStatus::Running], true) ? $event : null;
    }
}
