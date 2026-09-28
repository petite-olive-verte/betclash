<?php

declare(strict_types=1);

namespace App\Module\Admin\Service;

use App\Module\Admin\Entity\Penalty;
use App\Module\Admin\Event\PenaltyApplied;
use App\Module\Core\Entity\Participant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Poser une sanction : des points, parfois des jetons, toujours un motif et
 * un signataire (MVP-26, doc/13-tickets.md §1 — « pénalité par commande
 * console avec motif »).
 *
 * Le seul chemin de pénalité du dépôt. Il écrit la ligne, puis annonce :
 * Duels rejoue le classement, Betting retire les jetons. Rien n'est calculé
 * ici — ni points, ni solde.
 */
final readonly class ApplyPenalty
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(
        Participant $participant,
        int $points,
        int $tokens,
        string $reason,
        Participant $appliedBy,
        ?Uuid $relatedDuelId = null,
    ): Penalty {
        $penalty = new Penalty($participant, $points, $tokens, $reason, $appliedBy, $relatedDuelId);

        $this->entityManager->wrapInTransaction(function () use ($penalty): void {
            $this->entityManager->persist($penalty);
            $this->entityManager->flush();
        });

        $this->bus->dispatch(new PenaltyApplied(
            $penalty->getId(),
            $penalty->getEvent()->getId(),
            $participant->getId(),
            $penalty->getPoints(),
            $penalty->getTokens(),
            $penalty->getReason(),
            $appliedBy->getId(),
        ));

        return $penalty;
    }
}
