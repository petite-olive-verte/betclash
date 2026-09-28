<?php

declare(strict_types=1);

namespace App\Module\Duels\EventListener;

use App\Module\Admin\Event\PenaltyApplied;
use App\Module\Core\Entity\Event;
use App\Module\Duels\Service\RecomputeRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Une sanction en points, un classement recalculé (MVP-26).
 *
 * Duels écoute l'annonce d'Admin parce que les points sont à lui et à
 * personne d'autre (doc/10-securite.md §2) : Admin dit combien, Duels décide
 * où ça tombe au classement.
 */
#[AsMessageHandler]
final readonly class OnPenaltyApplied
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecomputeRanking $recompute,
    ) {
    }

    public function __invoke(PenaltyApplied $penalty): void
    {
        if (0 === $penalty->points) {
            return;
        }

        $event = $this->entityManager->find(Event::class, $penalty->eventId);

        if (!$event instanceof Event) {
            return;
        }

        ($this->recompute)($event);
    }
}
