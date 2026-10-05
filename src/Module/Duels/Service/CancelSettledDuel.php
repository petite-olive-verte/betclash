<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Event\DuelCancelled;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * L'annulation après verdict, et la réparation d'une annulation restée en
 * route (MVP-26, doc/06-paris-et-cotes.md §7).
 *
 * Le desk ne passe pas par ici : `CancelDuel` reste son chemin, et l'entité
 * lui refuse un duel réglé. Ce service-ci n'existe que pour la commande
 * console du commissaire.
 *
 * Deux moitiés, deux transactions : l'état du duel commit, **puis** l'annonce
 * part et Betting reprend l'argent de son côté. Rien ne les tient ensemble, et
 * c'est assumé — la réparation est de relancer la commande. Un duel déjà
 * `cancelled` n'est donc pas une erreur : on saute la transition et on rejoue
 * l'annonce, dont chaque conséquence est idempotente par sa clé ou par sa
 * machine à états.
 */
final readonly class CancelSettledDuel
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Duel $duel, string $reason, bool $replay = false): void
    {
        if (!\in_array($duel->getStatus(), [DuelStatus::Settled, DuelStatus::Cancelled], true)) {
            throw new InvalidDuel(\sprintf('Ce duel est « %s » : son annulation ne reprend aucun gain, et passe par l\'espace commissaire.', $duel->getStatus()->value));
        }

        // Le vainqueur se lit **avant** la transition : il reste posé sur le
        // duel annulé, et c'est lui qui dit à qui la prime de terrain a été
        // versée.
        //
        // Sauf s'il tenait le joker : celui-là n'a jamais touché le gain de
        // terrain (#135), donc l'annulation ne nomme personne et aucune ligne
        // de reprise ne vient lui retirer des jetons qu'il n'a pas reçus. Le
        // livre reste sans écriture à corriger (ADR-003).
        $winner = $duel->getWinner();

        if (null !== $winner && $duel->holdsJoker($winner)) {
            $winner = null;
        }

        if (DuelStatus::Settled === $duel->getStatus()) {
            $this->entityManager->wrapInTransaction(function () use ($duel, $reason, $replay): void {
                $duel->cancelAfterSettlement($reason, $replay);
                $duel->getRound()->follow();
                $this->entityManager->flush();
            });
        }

        $this->bus->dispatch(new DuelCancelled(
            $duel->getId(),
            $duel->getEvent()->getId(),
            $duel->getCancelReason() ?? $reason,
            $duel->isReplayed(),
            $winner?->getId(),
        ));
    }
}
