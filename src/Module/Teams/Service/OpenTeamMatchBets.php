<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchBetsOpened;
use App\Module\Teams\Repository\TeamMatchRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le moment des paris d'un match (#294) : le desk l'ouvre au mur, le marché
 * ouvre, et la salle parie depuis ses téléphones jusqu'à « Fermer les paris
 * et lancer le match » (`KickOffTeamMatch`).
 *
 * Le match est relu sous verrou : deux appuis du desk n'ouvrent pas deux fois.
 */
final readonly class OpenTeamMatchBets
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamMatchRepository $matches,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws InvalidTeamMatch jeu sans paris, match lancé ou annulé, paris déjà ouverts, autre match en cours
     */
    public function __invoke(TeamMatch $match): void
    {
        $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($match): void {
            $entityManager->refresh($match, LockMode::PESSIMISTIC_WRITE);
            $match->openBets($this->matches->ofEvent($match->getEvent()));
            $entityManager->flush();
        });

        $this->bus->dispatch(new TeamMatchBetsOpened(
            $match->getId(),
            $match->getEvent()->getId(),
            $match->getTeamA()->getId(),
            $match->getTeamA()->getName(),
            $match->getTeamB()->getId(),
            $match->getTeamB()->getName(),
        ));
    }
}
