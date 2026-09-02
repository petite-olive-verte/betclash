<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantWithdrawn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le forfait, prononcé par le commissaire (MVP-19) : une blessure, un
 * départ anticipé, quelqu'un qui ne veut plus jouer.
 *
 * Le participant garde ses points, ses jetons et son historique — il sort de
 * l'appariement, il ne disparaît pas. Ce que son forfait emporte, ce sont ses
 * duels en suspens : Duels les annule en écoutant `ParticipantWithdrawn`, et
 * Betting rembourse derrière, par le chemin ordinaire de l'annulation.
 */
final readonly class WithdrawParticipant
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Participant $participant): void
    {
        $participant->withdraw();
        $this->entityManager->flush();

        $this->bus->dispatch(new ParticipantWithdrawn(
            $participant->getId(),
            $participant->getEvent()->getId(),
            $participant->getNickname(),
        ));
    }
}
