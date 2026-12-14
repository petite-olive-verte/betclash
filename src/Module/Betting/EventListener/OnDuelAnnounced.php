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
use Symfony\Component\Uid\Uuid;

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
 *
 * Un **duel joker** ouvre son marché comme un autre (#135) : deux camps, deux
 * cotes, et celui qui tient le joker porte la mention à côté de son pseudo. Le
 * camp reste celui du joueur — c'est son identifiant que la garde « on ne parie
 * pas sur son duel » regarde, sans qu'il ait fallu l'écrire une seconde fois.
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

        // Un jeu réglé « sans paris » n'ouvre aucun marché (#276) : le
        // téléphone n'a alors rien à proposer sur ce match.
        if (null === $event || !$announced->opensBets) {
            return;
        }

        ($this->openMarket)(
            $event,
            SubjectType::Duel,
            $announced->duelId,
            MarketKind::Winner,
            [
                OutcomeDraft::player($this->label($announced, $announced->participantAId, $announced->nicknameA), $announced->participantAId),
                OutcomeDraft::player($this->label($announced, $announced->participantBId, $announced->nicknameB), $announced->participantBId),
            ],
        );
    }

    /**
     * Le libellé d'un camp : le pseudo, et la mention « (joker) » pour celui
     * qui le tient. C'est le nom sous lequel la salle aura parié — il ne change
     * plus après.
     */
    private function label(DuelAnnounced $announced, Uuid $participantId, string $nickname): string
    {
        return $announced->jokerId?->equals($participantId) ?? false
            ? \sprintf('%s (joker)', $nickname)
            : $nickname;
    }
}
