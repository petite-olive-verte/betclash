<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Contract\BallotGame;
use App\Module\Games\Contract\BestGameBallot;
use App\Module\Games\Contract\BestGameReaderInterface;
use App\Module\Games\Contract\ElectedGame;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\VoteRepository;

/**
 * Le vote du meilleur jeu, des bulletins à l'écran (doc/03-flow-partie.md §7).
 *
 * Pendant le scrutin : les jeux en lice et le nombre de votants. Après : le
 * jeu élu, recompté par `TallyVotes::elect()` — le calcul même qui paie le
 * parrain, pour que l'écran ne couronne pas un autre jeu que le livre de
 * comptes.
 */
final readonly class BestGameBoard implements BestGameReaderInterface
{
    public function __construct(
        private BallotBox $ballots,
        private VoteRepository $votes,
        private TallyVotes $tally,
    ) {
    }

    public function ballot(Event $event): ?BestGameBallot
    {
        $phase = $this->phaseToShow($event);

        if (!$phase instanceof Phase) {
            return null;
        }

        $open = $phase->isActive();

        return new BestGameBallot(
            $phase->getLabel(),
            $open,
            \array_map(
                static fn (Game $game): BallotGame => new BallotGame(
                    $game->getName(),
                    $game->getFormat()->icon(),
                    $game->getFormat()->label(),
                    $game->getSponsor()?->getNickname(),
                ),
                $this->ballots->votableGames($phase),
            ),
            $this->votes->votersOf($phase),
            $open ? null : $this->elected($phase),
        );
    }

    /**
     * Le scrutin ouvert s'il y en a un ; sinon le dernier dépouillé. Son
     * vainqueur n'est lu que par le commissaire : le mur et le téléphone le
     * taisent jusqu'au titre Meilleur créateur (#255).
     */
    private function phaseToShow(Event $event): ?Phase
    {
        $active = $event->getActivePhase();

        if ($active instanceof Phase && PhaseKind::Vote === $active->getKind()) {
            return $active;
        }

        $closed = null;

        foreach ($event->getPhases() as $phase) {
            if (PhaseKind::Vote === $phase->getKind()
                && PhaseStatus::Closed === $phase->getStatus()
                && (!$closed instanceof Phase || $phase->getPosition() > $closed->getPosition())) {
                $closed = $phase;
            }
        }

        return $closed;
    }

    private function elected(Phase $phase): ?ElectedGame
    {
        $election = $this->tally->elect($phase);

        if (null === $election) {
            return null;
        }

        [$game, $tallied] = $election;
        $sponsor = $game->getSponsor();

        return new ElectedGame(
            $game->getName(),
            $game->getFormat()->icon(),
            $game->getFormat()->label(),
            $tallied->points,
            $sponsor?->getNickname(),
            $sponsor?->getAvatar(),
        );
    }
}
