<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;

/**
 * Publier des tours d'équipes dans la mise en place d'un test (#148).
 *
 * Activer la phase du dimanche ne pose plus aucun match : ils naissent à la
 * publication d'un tour, comme les duels du samedi. Un test qui a besoin d'un
 * match d'équipe pour parler d'autre chose, la saisie, les paris, le mur,
 * passe donc par ici, une fois la phase ouverte et les équipes posées.
 *
 * Le jeu est le premier de ceux qui restent. Les tests qui regardent le choix
 * du jeu et ses refus sont `TeamRoundTest` et `DeskTeamRoundTest`.
 */
trait PublishesTeamRounds
{
    /**
     * Autant de tours que demandé, et les matchs qu'ils ont posés, dans leur
     * ordre de passage.
     *
     * Trois équipes et trois tours rendent les trois rencontres d'un round
     * robin, une par tour.
     *
     * @return list<TeamMatch>
     */
    protected static function publishTeamRounds(Event $event, int $rounds = 1): array
    {
        $matches = [];

        for ($round = 0; $round < $rounds; ++$round) {
            $published = self::getContainer()->get(PublishTeamRound::class)(
                $event,
                self::getContainer()->get(GenerateTeamRound::class)($event),
            );

            $matches = [...$matches, ...$published->getMatches()];
        }

        return $matches;
    }
}
