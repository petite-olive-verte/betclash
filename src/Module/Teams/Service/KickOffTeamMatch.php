<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchStarted;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le coup d'envoi d'un match aux points (#277) : le desk l'appuie quand le jeu
 * commence. Le guichet ferme (Betting écoute `TeamMatchStarted`), et le mur
 * passe le match « en cours ». Sans lui, on parierait jusqu'à la saisie du
 * score, sur un résultat déjà connu.
 */
final readonly class KickOffTeamMatch
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(TeamMatch $match): void
    {
        $this->entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($match): void {
            $match->kickOff();
            $entityManager->flush();
        });

        $this->bus->dispatch(new TeamMatchStarted($match->getId(), $match->getEvent()->getId()));
    }
}
