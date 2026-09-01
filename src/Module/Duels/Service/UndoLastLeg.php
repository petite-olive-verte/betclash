<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Duels\Entity\Duel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Le rattrapage du greffier : la dernière manche n'a jamais eu lieu (MVP-14,
 * artboard « Desk · Saisie duel »).
 *
 * Rien n'en sort — pas d'évènement, pas de jeton. Le marché reste fermé même
 * si c'était la première manche : les cotes ont été vues figées par toute la
 * salle, les rouvrir ferait un guichet qui bat de l'aile. Le duel, lui, reste
 * `running` : il a bel et bien commencé.
 *
 * Le refus d'un duel réglé vient de l'entité : reprendre une manche après le
 * verdict, ce serait reprendre des jetons déjà payés — c'est une annulation,
 * elle appartient au commissaire.
 */
final readonly class UndoLastLeg
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Duel $duel): Duel
    {
        $duel->undoLastLeg();
        $this->entityManager->flush();

        return $duel;
    }
}
