<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Event\TeamBattleCancelled;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Annule une bataille qui attend son survivant (#278), comme `CancelTeamMatch`
 * annule un match : l'écriture, puis le fait après le commit
 * (doc/01-architecture.md §4.2).
 */
final readonly class CancelTeamBattle
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws InvalidTeamMatch une bataille déjà réglée ou annulée
     */
    public function __invoke(TeamBattle $battle, string $reason): void
    {
        $this->entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($battle, $reason): void {
            $battle->cancel($reason);
            $entityManager->flush();
        });

        $this->bus->dispatch(new TeamBattleCancelled($battle->getId(), $battle->getEvent()->getId(), (string) $battle->getCancelReason()));
    }
}
