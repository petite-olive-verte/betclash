<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamMatchAnnounced;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un match d'équipe annoncé ouvre son marché, avec l'amorce de la maison sur
 * chaque camp (doc/06-paris-et-cotes.md §1 et §8).
 *
 * Betting ne va rien chercher chez Teams : les deux camps sont dans
 * l'évènement, avec leurs noms d'équipe — exactement comme `OnDuelAnnounced`
 * lit les pseudos dans le sien. Un camp d'équipe se désigne par `ref_team_id`,
 * jamais par un joueur (doc/02-base-de-donnees.md §6) : c'est ce qui fera
 * ensuite reconnaître ses membres au moment de leur refuser la mise.
 *
 * `OpenMarket` est idempotent sur son sujet : un `TeamMatchAnnounced`
 * redistribué rend le marché existant, sans seconde amorce.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchAnnounced
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OpenMarket $openMarket,
    ) {
    }

    public function __invoke(TeamMatchAnnounced $announced): void
    {
        $event = $this->entityManager->find(Event::class, $announced->eventId);

        // Un jeu réglé « sans paris » n'ouvre aucun marché (#276) : le
        // téléphone n'a alors rien à proposer sur ce match.
        if (null === $event || !$announced->opensBets) {
            return;
        }

        ($this->openMarket)(
            $event,
            SubjectType::TeamMatch,
            $announced->teamMatchId,
            MarketKind::Winner,
            [
                OutcomeDraft::team($announced->nameA, $announced->teamAId),
                OutcomeDraft::team($announced->nameB, $announced->teamBId),
            ],
        );
    }
}
