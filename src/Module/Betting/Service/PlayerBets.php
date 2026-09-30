<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\PlacedTicket;
use App\Module\Betting\Contract\PlayerBetsReaderInterface;
use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Board;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Core\Entity\Participant;

/**
 * Les mises d'un joueur, aplaties pour sortir de Betting (MVP-17).
 *
 * Rien n'est filtré : une mise retirée ou remboursée garde sa ligne, comme
 * elle garde la sienne au livre de comptes. La fiche « Moi » raconte ce qui
 * s'est passé, pas ce qui reste en jeu.
 */
final readonly class PlayerBets implements PlayerBetsReaderInterface
{
    public function __construct(
        private BetRepository $bets,
        private MarketBoard $board,
    ) {
    }

    public function betsOf(Participant $participant): array
    {
        /** @var array<string, Board> $boards un tableau par marché, lu une fois */
        $boards = [];

        return \array_map(
            function (Bet $bet) use (&$boards): PlacedTicket {
                $market = $bet->getMarket();
                $board = $boards[$market->getId()->toRfc4122()] ??= $this->board->of($market);
                $outcome = $bet->getOutcome()->getId()->toRfc4122();
                // Une mise retirée ou remboursée n'a plus de cote à elle :
                // elle garde celle de sa pose.
                $counts = \in_array($bet->getStatus(), [BetStatus::Active, BetStatus::Won, BetStatus::Lost], true)
                    && $board->has($outcome) && $board->row($outcome)->hasOdds();

                return new PlacedTicket(
                    $market->getId()->toRfc4122(),
                    $bet->getOutcome()->getLabel(),
                    $bet->getAmount(),
                    $bet->getStatus(),
                    $bet->getPayout(),
                    $bet->getOddsAtPlacement(),
                    $counts ? $board->row($outcome)->decimal : $bet->getOddsAtPlacement(),
                    $counts && BetStatus::Active === $bet->getStatus() ? $board->payout($outcome, $bet->getAmount()) : null,
                );
            },
            $this->bets->ofPlayer($participant),
        );
    }
}
