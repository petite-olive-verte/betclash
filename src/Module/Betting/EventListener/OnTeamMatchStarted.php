<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Teams\Event\TeamMatchStarted;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le coup d'envoi d'un match d'équipe ferme le guichet
 * (doc/06-paris-et-cotes.md §2).
 *
 * Les marchés d'un tour d'équipes s'ouvrent ensemble à sa publication (#148) ;
 * ils se ferment un par un, à la première manche de leur match. Un match sans marché
 * ne fait rien : ce n'est pas un incident, c'est une partie où l'on ne parie
 * pas.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchStarted
{
    public function __construct(
        private MarketRepository $markets,
        private CloseMarket $closeMarket,
    ) {
    }

    public function __invoke(TeamMatchStarted $started): void
    {
        $market = $this->markets->findOneBySubject(SubjectType::TeamMatch, $started->teamMatchId, MarketKind::Winner);

        if (null === $market || !$market->acceptsBets()) {
            return;
        }

        ($this->closeMarket)($market);
    }
}
