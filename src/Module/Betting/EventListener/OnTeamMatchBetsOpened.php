<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Service\OpenMarket;
use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamMatchBetsOpened;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le moment des paris d'un match ouvre son marché (#294), avec l'amorce de la
 * maison sur chaque camp (doc/06-paris-et-cotes.md §1 et §8). Un jeu sans
 * paris n'a pas de moment des paris : Teams ne l'ouvre pas.
 *
 * Betting ne va rien chercher chez Teams : les deux camps sont dans
 * l'évènement, avec leurs noms d'équipe — exactement comme `OnDuelAnnounced`
 * lit les pseudos dans le sien. Un camp d'équipe se désigne par `ref_team_id`,
 * jamais par un joueur (doc/02-base-de-donnees.md §6) : c'est ce qui fera
 * ensuite reconnaître ses membres au moment de leur refuser la mise.
 *
 * `OpenMarket` est idempotent sur son sujet : un `TeamMatchBetsOpened`
 * redistribué rend le marché existant, sans seconde amorce.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchBetsOpened
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OpenMarket $openMarket,
    ) {
    }

    public function __invoke(TeamMatchBetsOpened $opened): void
    {
        $event = $this->entityManager->find(Event::class, $opened->eventId);

        if (null === $event) {
            return;
        }

        ($this->openMarket)(
            $event,
            SubjectType::TeamMatch,
            $opened->teamMatchId,
            MarketKind::Winner,
            [
                OutcomeDraft::team($opened->nameA, $opened->teamAId),
                OutcomeDraft::team($opened->nameB, $opened->teamBId),
            ],
        );
    }
}
