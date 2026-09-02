<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\VoidMarket;
use App\Module\Duels\Event\DuelCancelled;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Un duel annulé rend ses mises, entières (doc/06-paris-et-cotes.md §7).
 *
 * Betting ne va rien lire chez Duels : le duel n'est ici qu'un identifiant de
 * sujet, et le motif du commissaire voyage avec l'annonce — c'est lui qu'on
 * lit ensuite sur la ligne du livre, à côté du remboursement.
 *
 * Un duel sans marché — un exempt, une partie où l'on ne parie pas — ne fait
 * rien. Un marché déjà réglé non plus : `Duel::cancel()` refuse en amont, et
 * `VoidMarket` refuserait ici.
 */
#[AsMessageHandler]
final readonly class OnDuelCancelled
{
    public function __construct(
        private MarketRepository $markets,
        private VoidMarket $voidMarket,
    ) {
    }

    public function __invoke(DuelCancelled $cancelled): void
    {
        $market = $this->markets->findOneBySubject(SubjectType::Duel, $cancelled->duelId, MarketKind::Winner);

        if (null === $market) {
            return;
        }

        ($this->voidMarket)($market, $cancelled->reason);
    }
}
