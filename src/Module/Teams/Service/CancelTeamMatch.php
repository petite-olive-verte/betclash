<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchCancelled;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Un match d'équipe qui ne se jouera pas (MVP-21).
 *
 * Le motif est obligatoire et public. Le match passe `cancelled`, sans
 * vainqueur — il n'a pas eu lieu.
 *
 * Les jetons ne sont pas son affaire : `TeamMatchCancelled` part sur le bus, et
 * Betting rembourse de son côté (doc/01-architecture.md §3.4).
 */
final readonly class CancelTeamMatch
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(TeamMatch $match, string $reason): void
    {
        $this->entityManager->wrapInTransaction(function () use ($match, $reason): void {
            $match->cancel($reason);
            $this->entityManager->flush();
        });

        $this->bus->dispatch(new TeamMatchCancelled(
            $match->getId(),
            $match->getEvent()->getId(),
            $match->getCancelReason() ?? $reason,
        ));
    }
}
