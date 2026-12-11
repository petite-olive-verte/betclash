<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Teams\Contract\BattleSurvivor;
use App\Module\Teams\Contract\BattleSurvivorReaderInterface;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Repository\TeamBattleRepository;

/**
 * Qui a survécu aux batailles de la partie (#278, #281). Une bataille annulée
 * ou en attente n'a pas de survivant et n'apparaît pas.
 */
final readonly class BattleSurvivors implements BattleSurvivorReaderInterface
{
    public function __construct(private TeamBattleRepository $battles)
    {
    }

    public function survivors(Event $event): array
    {
        $settled = $this->battles->settledOfEvent($event);

        // La dernière désignée d'abord : s'il y en a eu plusieurs, c'est la
        // finale de la soirée qui couronne.
        // À la seconde près, le tour le plus récent départage.
        \usort($settled, static fn (TeamBattle $a, TeamBattle $b): int => [$b->getSettledAt(), $b->getRound()->getNumber()] <=> [$a->getSettledAt(), $a->getRound()->getNumber()]);

        $survivors = [];

        foreach ($settled as $battle) {
            $survivor = $battle->getSurvivor();
            $team = $battle->getWinner();

            if (!$survivor instanceof Participant || !$team instanceof Team) {
                continue;
            }

            $survivors[] = new BattleSurvivor(
                $survivor->getId()->toRfc4122(),
                $survivor->getNickname(),
                $survivor->getAvatar(),
                $team->getId()->toRfc4122(),
                $team->getName(),
                $battle->getGameId()->toRfc4122(),
            );
        }

        return $survivors;
    }
}
