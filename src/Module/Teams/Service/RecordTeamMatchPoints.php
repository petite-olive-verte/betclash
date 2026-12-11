<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchScoreChanged;
use App\Module\Teams\Event\TeamMatchSettled;
use App\Module\Teams\Event\TeamMatchStarted;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le geste du desk sur un match aux points (#277) : le total de chaque
 * équipe, en un seul appui confirmé.
 *
 * Le pendant de {@see RecordTeamMatchLeg}, et les mêmes trois temps : le match
 * démarre s'il n'était qu'annoncé (le guichet ferme), le score s'écrit, et le
 * match se règle aussitôt. Les évènements partent après le commit
 * (doc/01-architecture.md §4.2). `TeamMatchScoreChanged` part aussi : c'est
 * lui qui tient le score à jour sur les écrans qui suivent le match.
 */
final readonly class RecordTeamMatchPoints
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(TeamMatch $match, int $scoreA, int $scoreB, ?Team $tiebreak = null): TeamMatch
    {
        $started = false;

        $this->entityManager->wrapInTransaction(function () use ($match, $scoreA, $scoreB, $tiebreak, &$started): void {
            if (TeamMatchStatus::Announced === $match->getStatus()) {
                $match->start();
                $started = true;
            }

            $match->settleOnPoints($scoreA, $scoreB, $tiebreak);

            $this->entityManager->flush();
        });

        if ($started) {
            $this->bus->dispatch(new TeamMatchStarted($match->getId(), $match->getEvent()->getId()));
        }

        $this->bus->dispatch(TeamMatchSettled::of($match));
        $this->bus->dispatch(new TeamMatchScoreChanged($match->getId(), $match->getEvent()->getId()));

        return $match;
    }
}
