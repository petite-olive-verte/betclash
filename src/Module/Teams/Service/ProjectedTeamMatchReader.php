<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Contract\ProjectedTeamBattle;
use App\Module\Teams\Contract\ProjectedTeamMatch;
use App\Module\Teams\Contract\ProjectedTeamMatchReaderInterface;
use App\Module\Teams\Domain\TeamMatchFocus;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;

/**
 * Le match du dimanche, aplati pour le mur (MVP-22).
 *
 * Le service charge, la règle de domaine élit — la même que celle du
 * téléphone, sans quoi le mur et la salle ne parleraient pas du même match.
 * Il n'a pas la garde de phase du lecteur joueur : le mur obéit au
 * commissaire, pas au programme.
 */
final readonly class ProjectedTeamMatchReader implements ProjectedTeamMatchReaderInterface
{
    public function __construct(
        private TeamMatchRepository $matches,
        private CatalogueReaderInterface $catalogue,
        private TeamBattleRepository $battles,
        private TeamRepository $teams,
    ) {
    }

    public function battle(Event $event): ?ProjectedTeamBattle
    {
        $battles = $this->battles->ofEvent($event);
        $focus = $event->getMasterFocusMatchId();

        foreach ($battles as $battle) {
            // Une bataille annulée laisse l'accroche sans effet, comme un
            // match annulé (ADR-030, « jamais l'annulé »).
            if (null !== $focus && $battle->getId()->equals($focus) && TeamMatchStatus::Cancelled !== $battle->getStatus()) {
                return $this->battleOf($event, $battle);
            }
        }

        foreach ($this->matches->ofEvent($event) as $match) {
            if (\in_array($match->getStatus(), TeamMatchStatus::pending(), true)) {
                return null;
            }
        }

        foreach ($battles as $battle) {
            if ($battle->isPending()) {
                return $this->battleOf($event, $battle);
            }
        }

        return null;
    }

    private function battleOf(Event $event, TeamBattle $battle): ProjectedTeamBattle
    {
        $wanted = $battle->getGameId()->toRfc4122();
        $game = null;

        foreach ($this->catalogue->forTeams($event) as $entry) {
            if ($entry->id->toRfc4122() === $wanted) {
                $game = $entry->name;
            }
        }

        return new ProjectedTeamBattle(
            $battle->getId()->toRfc4122(),
            $battle->getStatus(),
            $game,
            \array_map(static fn (Team $team): array => ['name' => $team->getName(), 'seed' => $team->getSeed()], $this->teams->ofEvent($event)),
            $battle->getSurvivor()?->getNickname(),
            $battle->getWinner()?->getName(),
            $battle->getWinner()?->getSeed(),
        );
    }

    public function projected(Event $event): ?ProjectedTeamMatch
    {
        $match = TeamMatchFocus::of($this->matches->ofEvent($event), $event->getMasterFocusMatchId());

        return $match instanceof TeamMatch ? $this->flatten($event, $match) : null;
    }

    private function flatten(Event $event, TeamMatch $match): ProjectedTeamMatch
    {
        return new ProjectedTeamMatch(
            $match->getId()->toRfc4122(),
            $match->getStatus(),
            $match->getNumber(),
            $match->getTeamA()->getId()->toRfc4122(),
            $match->getTeamA()->getName(),
            $match->getTeamB()->getId()->toRfc4122(),
            $match->getTeamB()->getName(),
            $this->gameName($event, $match),
            $match->getScoreA(),
            $match->getScoreB(),
            $match->getWinner()?->getId()->toRfc4122(),
            $match->getScoring(),
            $match->wonOnTiebreak(),
            $match->opensBets(),
            $match->isTakingBets(),
        );
    }

    /**
     * Un jeu retiré du catalogue après coup n'a plus de nom, et le mur s'en
     * passe plutôt que d'inventer un libellé.
     */
    private function gameName(Event $event, TeamMatch $match): ?string
    {
        $wanted = $match->getGameId()->toRfc4122();

        foreach ($this->catalogue->forTeams($event) as $game) {
            if ($game->id->toRfc4122() === $wanted) {
                return $game->name;
            }
        }

        return null;
    }
}
