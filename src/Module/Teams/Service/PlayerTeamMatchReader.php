<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Contract\PlayerTeamMatch;
use App\Module\Teams\Contract\PlayerTeamMatchReaderInterface;
use App\Module\Teams\Domain\TeamMatchFocus;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamMemberRepository;

/**
 * Le match du dimanche, aplati et tourné du côté du lecteur (MVP-22).
 *
 * Le service charge, la règle de domaine élit : il ne sait rien de l'ordre
 * dans lequel les matchs méritent l'écran, et c'est ce qui permet de vérifier
 * cet ordre sans base.
 *
 * La garde de phase est ici et non dans la règle : « quel match la salle
 * regarde » et « le téléphone en parle-t-il » sont deux questions, et seule la
 * seconde dépend du programme. Le mur, lui, obéit au commissaire et pose la
 * même question sans la garde.
 */
final readonly class PlayerTeamMatchReader implements PlayerTeamMatchReaderInterface
{
    public function __construct(
        private TeamMatchRepository $matches,
        private TeamMemberRepository $members,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    public function matchOf(Participant $participant): ?PlayerTeamMatch
    {
        $event = $participant->getEvent();

        if (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            return null;
        }

        $match = TeamMatchFocus::of($this->matches->ofEvent($event), $event->getMasterFocusMatchId());

        if (!$match instanceof TeamMatch) {
            return null;
        }

        return $this->orient($event, $match, $this->members->of($event, $participant)?->getTeamId());
    }

    private function orient(Event $event, TeamMatch $match, ?string $teamId): PlayerTeamMatch
    {
        $a = $match->getTeamA();
        $b = $match->getTeamB();
        // Le camp du lecteur passe en premier quand il en a un ; sinon les
        // deux équipes restent dans leur ordre, le public n'ayant pas de côté.
        $readerIsB = $teamId === $b->getId()->toRfc4122();
        $team = $readerIsB ? $b : $a;
        $opponent = $readerIsB ? $a : $b;

        return new PlayerTeamMatch(
            $match->getId()->toRfc4122(),
            $match->getStatus(),
            $match->getNumber(),
            null !== $teamId && ($readerIsB || $teamId === $a->getId()->toRfc4122()),
            $team->getName(),
            $opponent->getName(),
            $readerIsB ? $match->getScoreB() : $match->getScoreA(),
            $readerIsB ? $match->getScoreA() : $match->getScoreB(),
            $match->getLegsToWin(),
            $this->gameName($event, $match),
            $this->hasWon($match, $team),
            $match->getScoring(),
            $match->wonOnTiebreak(),
            $match->isTakingBets(),
        );
    }

    private function hasWon(TeamMatch $match, Team $team): bool
    {
        return TeamMatchStatus::Settled === $match->getStatus()
            && true === $match->getWinner()?->getId()->equals($team->getId());
    }

    /**
     * Un jeu retiré du catalogue après coup n'a plus de nom, et l'écran s'en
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
