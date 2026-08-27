<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Core\Entity\Event;
use App\Module\Duels\Event\DuelAnnounced;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un duel annoncé ouvre son marché, avec l'amorce de la maison sur chaque camp
 * (doc/03-flow-partie.md §4, doc/06-paris-et-cotes.md §8).
 *
 * Betting ne va rien chercher chez Duels : les deux camps sont dans
 * l'évènement, avec leurs pseudos. C'est aussi ce qui rend le marché lisible
 * si le joueur change de pseudo plus tard — le camp garde le nom sous lequel
 * la salle a parié.
 *
 * `OpenMarket` est idempotent sur son sujet : un `DuelAnnounced` redistribué
 * rend le marché existant, sans seconde amorce.
 */
#[AsMessageHandler]
final readonly class OnDuelAnnounced
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OpenMarket $openMarket,
    ) {
    }

    public function __invoke(DuelAnnounced $announced): void
    {
        $event = $this->entityManager->find(Event::class, $announced->eventId);

        if (null === $event) {
            return;
        }

        ($this->openMarket)(
            $event,
            SubjectType::Duel,
            $announced->duelId,
            MarketKind::Winner,
            [
                OutcomeDraft::player($announced->nicknameA, $announced->participantAId),
                OutcomeDraft::player($announced->nicknameB, $announced->participantBId),
            ],
        );
    }
}
