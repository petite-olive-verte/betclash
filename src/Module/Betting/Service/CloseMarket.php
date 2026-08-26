<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Event\MarketClosed;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le coup d'envoi : la première manche fige les cotes et ferme le guichet
 * (doc/06-paris-et-cotes.md §2). Le commissaire peut aussi fermer à la main.
 *
 * Fermer un marché déjà fermé ne coûte rien : le greffier qui ressaisit une
 * manche ne doit pas tomber sur une erreur. Fermer un marché réglé ou annulé,
 * en revanche, est refusé par la machine à états — c'est un incident.
 */
final readonly class CloseMarket
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Market $market): void
    {
        if (MarketStatus::Closed === $market->getStatus()) {
            return;
        }

        $market->close();
        $this->entityManager->flush();

        $this->bus->dispatch(new MarketClosed($market->getId(), $market->getEvent()->getId()));
    }
}
