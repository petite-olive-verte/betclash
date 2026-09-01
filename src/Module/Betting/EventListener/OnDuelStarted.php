<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\CloseMarket;
use App\Module\Duels\Event\DuelStarted;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le coup d'envoi ferme le guichet (doc/06-paris-et-cotes.md §2).
 *
 * Betting ne va rien lire chez Duels : le duel n'est ici qu'un identifiant de
 * sujet, celui sous lequel le marché a été ouvert.
 *
 * Un duel sans marché — Betting inactif, marché déjà annulé — ne fait rien :
 * ce n'est pas un incident, c'est une partie où l'on ne parie pas.
 */
#[AsMessageHandler]
final readonly class OnDuelStarted
{
    public function __construct(
        private MarketRepository $markets,
        private CloseMarket $closeMarket,
    ) {
    }

    public function __invoke(DuelStarted $started): void
    {
        $market = $this->markets->findOneBySubject(SubjectType::Duel, $started->duelId, MarketKind::Winner);

        if (null === $market || !$market->acceptsBets()) {
            return;
        }

        ($this->closeMarket)($market);
    }
}
