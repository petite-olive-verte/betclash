<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Event\TeamMatchScoreChanged;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le rattrapage du greffier : la dernière manche saisie n'a jamais eu lieu
 * (MVP-21, pendant de `Duels\Service\UndoLastLeg`).
 *
 * Il s'arrête au règlement, et c'est `TeamMatch::undoLastLeg()` qui le tient :
 * défaire un match réglé reprendrait des primes déjà versées, ce qui est une
 * annulation et appartient au commissaire.
 *
 * Le guichet ne se rouvre pas pour autant : le match a commencé, et une
 * manche reprise ne le décommence pas.
 */
final readonly class UndoLastTeamMatchLeg
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(TeamMatch $match): TeamMatch
    {
        $this->entityManager->wrapInTransaction(function () use ($match): void {
            $match->undoLastLeg();
            $this->entityManager->flush();
        });

        $this->bus->dispatch(new TeamMatchScoreChanged($match->getId(), $match->getEvent()->getId()));

        return $match;
    }
}
