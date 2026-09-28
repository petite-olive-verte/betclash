<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Event\MarketClosed;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le coup d'envoi : la première manche fige les cotes et ferme le guichet
 * (doc/06-paris-et-cotes.md §2). Le commissaire peut aussi fermer à la main.
 *
 * La fermeture prend un verrou **exclusif** sur la ligne du marché, comme
 * doc/06 §5 le demande, et relit le statut sous ce verrou (#130). Les deux
 * gestes vont ensemble : le verrou sérialise la pose, qui tient la même ligne
 * en partagé ; la relecture fait que la garde d'idempotence décide sur l'état
 * réel, et non sur une entité chargée au début de la requête.
 *
 * Fermer un marché déjà fermé ne coûte rien : le greffier qui ressaisit une
 * manche ne doit pas tomber sur une erreur, et quatre chemins ferment — le
 * coup d'envoi d'un duel ou d'un match d'équipe, et le verdict de l'un ou de
 * l'autre quand il trouve le guichet encore ouvert. Sans relecture, le second
 * arrivé se prenait un échec de verrou optimiste en pleine salle. Fermer un
 * marché réglé ou annulé, en revanche, est refusé par la machine à états :
 * c'est un incident.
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
        // Chemin rapide, sans verrou : un marché qu'on sait déjà fermé n'a pas
        // à prendre la ligne en exclusif au moment précis où la salle mise.
        if (MarketStatus::Closed === $market->getStatus()) {
            return;
        }

        $closed = $this->entityManager->wrapInTransaction(
            static function (EntityManagerInterface $entityManager) use ($market): bool {
                $entityManager->refresh($market, LockMode::PESSIMISTIC_WRITE);

                if (MarketStatus::Closed === $market->getStatus()) {
                    return false;
                }

                $market->close();
                $entityManager->flush();

                return true;
            },
        );

        // Hors transaction, et seulement si cette fermeture-ci a fermé : le
        // mur ne doit pas annoncer deux fois le même coup d'envoi.
        if ($closed) {
            $this->bus->dispatch(new MarketClosed($market->getId(), $market->getEvent()->getId()));
        }
    }
}
