<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Service\CreditStartingTokens;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La cagnotte de départ : +100 jetons à qui entre dans la partie, joueur comme
 * spectateur — on parie des deux côtés de la ligne (doc/13-tickets.md, MVP-07).
 *
 * Betting ne connaît de Core que son évènement de domaine et ses deux entités
 * de tronc commun (doc/01-architecture.md §3.4) : le participant se relit par
 * l'`EntityManager`, pas par le repository de l'autre module.
 *
 * L'écriture elle-même vit dans `CreditStartingTokens`, parce que la relance la
 * refait pour toute la salle d'un coup (#147).
 */
#[AsMessageHandler]
final readonly class OnParticipantJoined
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CreditStartingTokens $credit,
    ) {
    }

    public function __invoke(ParticipantJoined $arrival): void
    {
        $participant = $this->entityManager->find(Participant::class, $arrival->participantId);

        if (!$participant instanceof Participant) {
            return;
        }

        ($this->credit)($participant);
    }
}
