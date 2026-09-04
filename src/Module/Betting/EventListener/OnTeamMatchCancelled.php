<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\VoidMarket;
use App\Module\Teams\Event\TeamMatchCancelled;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un match d'équipe annulé rend ses mises, entières
 * (doc/06-paris-et-cotes.md §7).
 *
 * Betting ne va rien lire chez Teams : le match n'est ici qu'un identifiant de
 * sujet, et le motif voyage avec l'annonce — c'est lui qu'on lit ensuite sur
 * la ligne du livre, à côté du remboursement.
 *
 * Un match sans marché ne fait rien. Un marché déjà réglé non plus :
 * `TeamMatch::cancel()` refuse en amont, et `VoidMarket` refuserait ici.
 */
#[AsMessageHandler]
final readonly class OnTeamMatchCancelled
{
    public function __construct(
        private MarketRepository $markets,
        private VoidMarket $voidMarket,
    ) {
    }

    public function __invoke(TeamMatchCancelled $cancelled): void
    {
        $market = $this->markets->findOneBySubject(SubjectType::TeamMatch, $cancelled->teamMatchId, MarketKind::Winner);

        if (null === $market) {
            return;
        }

        ($this->voidMarket)($market, $cancelled->reason);
    }
}
