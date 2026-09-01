<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Contract\PlacedTicket;
use App\Module\Betting\Contract\PlayerBetsReaderInterface;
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
    public function __construct(private BetRepository $bets)
    {
    }

    public function betsOf(Participant $participant): array
    {
        return \array_map(
            static fn (Bet $bet): PlacedTicket => new PlacedTicket(
                $bet->getMarket()->getId()->toRfc4122(),
                $bet->getOutcome()->getLabel(),
                $bet->getAmount(),
                $bet->getStatus(),
                $bet->getPayout(),
                $bet->getOddsAtPlacement(),
            ),
            $this->bets->ofPlayer($participant),
        );
    }
}
