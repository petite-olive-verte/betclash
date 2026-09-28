<?php

declare(strict_types=1);

namespace App\Module\Duels\EventListener;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Event\DuelCancelled;
use App\Module\Duels\Service\RecomputeRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un duel annulé, un classement recalculé (MVP-26).
 *
 * Avant le verdict, ça ne change rien : un duel sans points ne pesait pas au
 * classement. Après, c'est tout l'objet de l'annulation — le calcul ne lit que
 * les duels réglés, et le duel annulé en sort d'un coup, avec les points et le
 * Buchholz qu'il donnait aux deux joueurs.
 *
 * Le recalcul est entier et idempotent : le rejouer ne coûte que lui-même.
 */
#[AsMessageHandler]
final readonly class OnDuelCancelled
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecomputeRanking $recompute,
    ) {
    }

    public function __invoke(DuelCancelled $cancelled): void
    {
        $event = $this->entityManager->find(Event::class, $cancelled->eventId);

        if (!$event instanceof Event) {
            return;
        }

        ($this->recompute)($event);
    }
}
