<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Event\DuelCancelled;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le commissaire arrête un duel : match arrangé, blessure, forfait, terrain
 * inondé (MVP-19, doc/03-flow-partie.md §3.1).
 *
 * Le motif est obligatoire et public. Le duel passe `cancelled`, sans
 * vainqueur ni points — il n'a pas eu lieu — et le tour, qui suit ses duels,
 * se clôt si c'était le dernier en suspens. Sans ce rappel, un tour dont on
 * annule le dernier duel resterait « en cours » jusqu'à la fin du week-end.
 *
 * Les jetons ne sont pas son affaire : `DuelCancelled` part sur le bus, et
 * Betting rembourse de son côté (doc/01-architecture.md §3.4).
 */
final readonly class CancelDuel
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Duel $duel, string $reason, bool $replay = false): void
    {
        $this->entityManager->wrapInTransaction(function () use ($duel, $reason, $replay): void {
            $duel->cancel($reason, $replay);
            $duel->getRound()->follow();
            $this->entityManager->flush();
        });

        $this->bus->dispatch(new DuelCancelled(
            $duel->getId(),
            $duel->getEvent()->getId(),
            $duel->getCancelReason() ?? $reason,
            $replay,
        ));
    }
}
