<?php

declare(strict_types=1);

namespace App\Module\Betting\Realtime;

use App\Module\Betting\Event\BetPlaced;
use App\Module\Betting\Event\BetWithdrawn;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\MarketBoard;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Betting pousse ce qui bouge sur ses marchés, et rien d'autre
 * (doc/07-temps-reel.md §3).
 *
 * Un jeton entre ou sort d'une cagnotte : les cotes ont changé pour toute la
 * salle, pas seulement pour celui qui a misé. On repousse donc le tableau
 * entier — les deux tuiles et la cagnotte totale — plutôt que la seule tuile
 * touchée : les parts se recalculent ensemble, et un fragment qui n'en
 * porterait qu'une laisserait l'autre menteuse.
 *
 * Le fragment est rendu **une fois** et reçu tel quel par tous les abonnés :
 * il ne dépend donc de personne en particulier. Ce qui dépend du lecteur — son
 * solde, ses mises, son plafond — ne passe pas par ce canal.
 */
final readonly class MarketPublisher
{
    public function __construct(
        private MarketRepository $markets,
        private MarketBoard $board,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onBetPlaced(BetPlaced $bet): void
    {
        $this->pushOdds($bet->eventId, $bet->marketId);
    }

    #[AsMessageHandler]
    public function onBetWithdrawn(BetWithdrawn $bet): void
    {
        $this->pushOdds($bet->eventId, $bet->marketId);
    }

    private function pushOdds(Uuid $eventId, Uuid $marketId): void
    {
        $market = $this->markets->find($marketId);

        if (null === $market) {
            return;
        }

        $this->publish->stream(
            Topic::market($eventId, $marketId),
            'realtime/_market-odds.html.twig',
            [
                'market' => $market,
                'board' => $this->board->of($market),
            ],
        );
    }
}
