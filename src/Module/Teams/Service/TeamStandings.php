<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Domain\TeamMatchOutcome;
use App\Module\Teams\Domain\TeamRanking;
use App\Module\Teams\Domain\TeamRankingRow;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;

/**
 * Le classement par équipe, calculé depuis les matchs réglés (MVP-21).
 *
 * Il vit ici plutôt que recopié dans le lecteur **et** dans le recalcul :
 * deux implémentations du même départage donneraient un mur qui ne dit pas la
 * même chose que la base, et personne ne saurait laquelle croire.
 *
 * C'est ce service qui applique le barème de l'édition : les points ne sont
 * pas figés sur le match — doc/02-base-de-donnees.md §5 ne leur donne pas de
 * colonne — ils se déduisent du score et de `teams.points`.
 */
final readonly class TeamStandings
{
    public function __construct(
        private TeamRepository $teams,
        private TeamMatchRepository $matches,
        private TeamBattleRepository $battles,
    ) {
    }

    /**
     * @return list<TeamRankingRow>
     */
    public function rows(Event $event): array
    {
        $seeds = [];

        foreach ($this->teams->ofEvent($event) as $team) {
            $seeds[$team->getId()->toRfc4122()] = $team->getSeed();
        }

        // Une bataille gagnée vaut une victoire hors manches (#278, ADR-058).
        $win = $event->getRules()->teams->pointsForAWin();
        $battles = [];

        foreach ($this->battles->settledOfEvent($event) as $battle) {
            $winner = $battle->getWinner();

            if (null !== $winner) {
                $battles[] = [$winner->getId()->toRfc4122(), $win];
            }
        }

        return TeamRanking::of($seeds, $this->outcomes($event), $battles);
    }

    /**
     * @return list<TeamMatchOutcome>
     */
    private function outcomes(Event $event): array
    {
        $outcomes = [];

        foreach ($this->matches->settledOfEvent($event) as $match) {
            $outcome = $this->outcomeOf($match);

            if ($outcome instanceof TeamMatchOutcome) {
                $outcomes[] = $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * Un match réglé sans vainqueur n'existe pas — `TeamMatch::settle()`
     * l'exige — mais le type le permet, et le classement n'a rien à en dire.
     */
    private function outcomeOf(TeamMatch $match): ?TeamMatchOutcome
    {
        $winner = $match->getWinner();

        if (!$winner instanceof Team) {
            return null;
        }

        $winnerIsA = $winner->getId()->equals($match->getTeamA()->getId());
        $winnerLegs = $winnerIsA ? $match->getScoreA() : $match->getScoreB();
        $loserLegs = $winnerIsA ? $match->getScoreB() : $match->getScoreA();

        $scale = $match->getEvent()->getRules()->teams;
        // Le barème se lit en manches. Hors manches, une victoire vaut le
        // meilleur gain, une défaite rien (#277, ADR-058).
        $legs = ScoringMode::Legs === $match->getScoring();

        return new TeamMatchOutcome(
            $winner->getId()->toRfc4122(),
            ($winnerIsA ? $match->getTeamB() : $match->getTeamA())->getId()->toRfc4122(),
            $winnerLegs,
            $loserLegs,
            $legs ? $scale->pointsFor($winnerLegs, $loserLegs) : $scale->pointsForAWin(),
            $legs ? $scale->pointsFor($loserLegs, $winnerLegs) : 0,
        );
    }
}
