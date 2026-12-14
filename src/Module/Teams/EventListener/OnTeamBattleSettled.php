<?php

declare(strict_types=1);

namespace App\Module\Teams\EventListener;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamBattleSettled;
use App\Module\Teams\Service\RecomputeTeamRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Une bataille réglée compte une victoire à l'équipe du survivant (#278) :
 * le classement par équipe se recalcule, comme après un match.
 */
#[AsMessageHandler]
final readonly class OnTeamBattleSettled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecomputeTeamRanking $recompute,
    ) {
    }

    public function __invoke(TeamBattleSettled $verdict): void
    {
        $event = $this->entityManager->find(Event::class, $verdict->eventId);

        if ($event instanceof Event) {
            ($this->recompute)($event);
        }
    }
}
