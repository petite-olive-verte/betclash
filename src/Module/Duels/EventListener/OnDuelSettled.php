<?php

declare(strict_types=1);

namespace App\Module\Duels\EventListener;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Event\DuelSettled;
use App\Module\Duels\Service\RecomputeRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un duel réglé, un classement recalculé (MVP-15, doc/03-flow-partie.md §4).
 *
 * Duels écoute son propre verdict : c'est le module qui tient les points, et
 * personne d'autre n'a le droit de les écrire (doc/10-securite.md §2).
 */
#[AsMessageHandler]
final readonly class OnDuelSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecomputeRanking $recompute,
    ) {
    }

    public function __invoke(DuelSettled $verdict): void
    {
        $event = $this->entityManager->find(Event::class, $verdict->eventId);

        if (!$event instanceof Event) {
            return;
        }

        ($this->recompute)($event);
    }
}
