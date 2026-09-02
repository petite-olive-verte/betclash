<?php

declare(strict_types=1);

namespace App\Module\Betting\Realtime;

use App\Module\Betting\Event\BetPlaced;
use App\Module\Betting\Event\BetWithdrawn;
use App\Module\Betting\Event\MarketClosed;
use App\Module\Betting\Event\MarketSettled;
use App\Module\Betting\Event\MarketVoided;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\MarketBoard;
use App\Module\Betting\Service\MarketSnapshots;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Betting pousse ce qui bouge sur ses marchés, et rien d'autre
 * (doc/07-temps-reel.md §3).
 *
 * Quatre moments : un jeton entre dans une cagnotte, un jeton en sort, le
 * guichet ferme, le marché se solde. Les cotes ont alors changé pour toute la
 * salle, pas seulement pour celui qui a misé. On repousse donc le tableau
 * **entier** — les deux camps et la cagnotte totale — plutôt que la seule
 * tuile touchée : les parts se recalculent ensemble, et un fragment qui n'en
 * porterait qu'une laisserait l'autre menteuse.
 *
 * Le fragment est rendu **une fois** et reçu tel quel par tous les abonnés :
 * il ne dépend donc de personne en particulier. Ce qui dépend du lecteur — son
 * solde, ses mises, son plafond — ne passe pas par ce canal.
 *
 * Une précision qui compte au règlement : l'instantané cesse de porter des
 * cotes dès que le marché est réglé ou annulé. La cagnotte est la somme des
 * mises encore posées ; une fois payées, il n'en reste que l'amorce de la
 * maison, et republier « 2,00 » écraserait la cote de fermeture sur le mur
 * comme sur les téléphones restés ouverts.
 */
final readonly class MarketPublisher
{
    public function __construct(
        private MarketRepository $markets,
        private MarketBoard $board,
        private MarketSnapshots $snapshots,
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

    #[AsMessageHandler]
    public function onMarketClosed(MarketClosed $market): void
    {
        // Les mises sont encore posées à cet instant — `CloseMarket` n'y
        // touche pas — donc ce sont les vraies cotes de fermeture qui partent,
        // celles que la salle doit garder sous les yeux pendant le duel.
        $this->pushOdds($market->eventId, $market->marketId);
    }

    #[AsMessageHandler]
    public function onMarketSettled(MarketSettled $market): void
    {
        $this->pushOdds($market->eventId, $market->marketId);
    }

    #[AsMessageHandler]
    public function onMarketVoided(MarketVoided $market): void
    {
        $this->pushOdds($market->eventId, $market->marketId);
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
                'snapshot' => $this->snapshots->of($market),
            ],
        );
    }
}
