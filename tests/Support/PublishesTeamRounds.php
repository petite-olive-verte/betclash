<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\OpenTeamMatchBets;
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
     * robin, une par tour. `withBets` ouvre en plus le moment des paris de
     * chacun (#294), pour un test qui parle du marché.
     *
     * @return list<TeamMatch>
     */
    protected static function publishTeamRounds(Event $event, int $rounds = 1, bool $withBets = false): array
    {
        $matches = [];

        for ($round = 0; $round < $rounds; ++$round) {
            $published = self::getContainer()->get(PublishTeamRound::class)(
                $event,
                self::getContainer()->get(GenerateTeamRound::class)($event),
            );

            $matches = [...$matches, ...$published->getMatches()];
        }

        if ($withBets) {
            self::opensTheBets(...$matches);
        }

        return $matches;
    }

    /**
     * Le moment des paris de ces matchs (#294) : leur marché n'ouvre plus à
     * la publication, mais quand le desk l'ouvre au mur.
     */
    protected static function opensTheBets(TeamMatch ...$matches): void
    {
        foreach ($matches as $match) {
            self::getContainer()->get(OpenTeamMatchBets::class)($match);
        }
    }
}
