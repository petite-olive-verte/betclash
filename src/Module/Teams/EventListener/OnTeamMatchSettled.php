<?php

declare(strict_types=1);

namespace App\Module\Teams\EventListener;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamMatchSettled;
use App\Module\Teams\Service\RecomputeTeamRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un match réglé, un classement par équipe recalculé (MVP-21).
 *
 * Teams écoute son propre verdict : c'est le module qui tient les points des
 * équipes, et personne d'autre n'a le droit de les écrire
 * (doc/10-securite.md §2). C'est déjà la forme de
 * `Duels\EventListener\OnDuelSettled`.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecomputeTeamRanking $recompute,
    ) {
    }

    public function __invoke(TeamMatchSettled $verdict): void
    {
        $event = $this->entityManager->find(Event::class, $verdict->eventId);

        if (!$event instanceof Event) {
            return;
        }

        ($this->recompute)($event);
    }
}
