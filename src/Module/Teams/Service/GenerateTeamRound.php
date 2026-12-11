<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\RoundRobin;
use App\Module\Teams\Domain\TeamRoundPreview;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;

/**
 * Composer le prochain tour d'équipes, sans rien écrire (#148,
 * doc/03-flow-partie.md §6).
 *
 * Le dimanche se tient comme le samedi. Le desk choisit un jeu d'équipe parmi
 * ceux qu'aucun tour d'équipes ne porte, chaque équipe y joue une fois, et
 * l'adversaire tourne d'un jeu au suivant. Le service rassemble ce que la
 * rotation demande, appelle le domaine pur, et rend un aperçu. C'est le
 * commissaire qui décide ensuite : publier, ou régénérer.
 */
final readonly class GenerateTeamRound
{
    public const string GESTURE = 'de générer un tour d\'équipes';

    public function __construct(
        private SundayPhase $sunday,
        private TeamRoundRepository $rounds,
        private TeamRepository $teams,
        private TeamMatchRepository $matches,
        private UnplayedTeamGames $unplayedGames,
        private TeamBattleRepository $battles,
    ) {
    }

    public function __invoke(Event $event, ?string $gameId = null): TeamRoundPreview
    {
        $this->sunday->refuseUnlessOpen($event, self::GESTURE);

        $number = $this->rounds->lastNumber($event) + 1;
        $game = $this->unplayedGames->refuseUnlessPlayable($event, $gameId);
        $teams = $this->teams->ofEvent($event);

        if (\count($teams) < 2) {
            throw new InvalidTeamRound(self::tooFewTeams(\count($teams)));
        }

        $names = [];

        foreach ($teams as $team) {
            $names[$team->getId()->toRfc4122()] = $team->getName();
        }

        // Le cran de la rotation est le nombre de tours à matchs déjà
        // publiés : une bataille (#278) réunit toutes les équipes et n'avance
        // pas la rotation, sans quoi des paires sauteraient.
        $pairing = RoundRobin::round(
            \array_map(static fn (Team $team): string => $team->getId()->toRfc4122(), $teams),
            $number - 1 - \count($this->battles->ofEvent($event)),
            $this->pastOpponents($event),
        );

        return new TeamRoundPreview($number, $game, $pairing, $names);
    }

    /**
     * La phrase du refus, que le desk affiche aussi à la place du formulaire :
     * une situation, une seule formulation.
     */
    public static function tooFewTeams(int $teams): string
    {
        return \sprintf('Il faut au moins deux équipes pour générer un tour, et il y en a %d. Forme-les dans la section « Les équipes ».', $teams);
    }

    /**
     * Qui s'est déjà rencontré dans la partie, tous jeux confondus. Le cercle
     * ne ramène personne tant que le catalogue ne dépasse pas sa longueur.
     * Au-delà, une paire revient, et la rotation la déclare.
     *
     * @return array<string, list<string>>
     */
    private function pastOpponents(Event $event): array
    {
        $opponents = [];

        foreach ($this->matches->history($event) as $match) {
            $a = $match->getTeamA()->getId()->toRfc4122();
            $b = $match->getTeamB()->getId()->toRfc4122();

            $opponents[$a][] = $b;
            $opponents[$b][] = $a;
        }

        return $opponents;
    }
}
