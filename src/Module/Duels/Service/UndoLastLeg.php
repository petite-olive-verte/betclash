<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Event\LegRecorded;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le rattrapage du greffier : la dernière manche n'a jamais eu lieu (MVP-14,
 * artboard « Desk · Saisie duel »).
 *
 * Rien n'en sort que la manche annoncée — pas de jeton, pas de verdict. Le
 * marché reste fermé même si c'était la première manche : les cotes ont été
 * vues figées par toute la salle, les rouvrir ferait un guichet qui bat de
 * l'aile. Le duel, lui, reste `running` : il a bel et bien commencé.
 *
 * `LegRecorded` part quand même, et c'est tout l'objet du geste : un score que
 * le greffier reprend doit redescendre sur les deux téléphones, sinon ils
 * gardent une manche qui n'a pas eu lieu (MVP-16).
 *
 * Le refus d'un duel réglé vient de l'entité : reprendre une manche après le
 * verdict, ce serait reprendre des jetons déjà payés — c'est une annulation,
 * elle appartient au commissaire.
 */
final readonly class UndoLastLeg
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Duel $duel): Duel
    {
        $duel->undoLastLeg();
        $this->entityManager->flush();

        $this->bus->dispatch(new LegRecorded($duel->getId(), $duel->getEvent()->getId()));

        return $duel;
    }
}
