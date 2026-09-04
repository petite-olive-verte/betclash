<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamRankingUpdated;
use App\Module\Teams\Repository\TeamRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Rejouer le classement du dimanche, des matchs réglés jusqu'aux colonnes de
 * `team_team` (MVP-21, doc/02-base-de-donnees.md §5).
 *
 * Entier, jamais par différence : c'est la règle que suit déjà
 * `Duels\Service\RecomputeRanking`, et le service est donc idempotent par
 * construction — deux passages sur les mêmes matchs écrivent la même chose.
 *
 * Ce qu'il écrit est le **trace durable** que MVP-20 avait laissée à zéro en
 * annonçant que MVP-21 la remplirait : les points, les victoires et les
 * défaites de chaque équipe. Le rang et la différence de manches ne sont pas
 * stockés — doc/02 §5 ne leur donne pas de colonne — et se relisent par
 * `TeamStandings`.
 */
final readonly class RecomputeTeamRanking
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TeamStandings $standings,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $this->entityManager->wrapInTransaction(function () use ($event): void {
            $byId = [];

            foreach ($this->teams->ofEvent($event) as $team) {
                $byId[$team->getId()->toRfc4122()] = $team;
            }

            foreach ($this->standings->rows($event) as $row) {
                // Le classement ne parle que des équipes qu'on vient de lire,
                // mais l'ordre de lecture n'est pas une garantie de type : une
                // ligne orpheline se saute plutôt que de tomber.
                if (isset($byId[$row->teamId])) {
                    $byId[$row->teamId]->record($row);
                }
            }

            $this->entityManager->flush();
        });

        $this->bus->dispatch(new TeamRankingUpdated($event->getId()));
    }
}
