<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Service\Ledger;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La cagnotte de départ : +100 jetons à qui entre dans la partie, joueur comme
 * spectateur — on parie des deux côtés de la ligne (doc/13-tickets.md, MVP-07).
 *
 * Betting ne connaît de Core que son évènement de domaine et ses deux entités
 * de tronc commun (doc/01-architecture.md §3.4) : le participant se relit par
 * l'`EntityManager`, pas par le repository de l'autre module.
 */
#[AsMessageHandler]
final readonly class OnParticipantJoined
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ledger $ledger,
        private BetclashConfig $config,
    ) {
    }

    public function __invoke(ParticipantJoined $arrivee): void
    {
        $montant = $this->config->betting->startingTokens;

        if ($montant <= 0) {
            return;
        }

        $participant = $this->entityManager->find(Participant::class, $arrivee->participantId);

        if (null === $participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $participant->getEvent(),
            $participant,
            $montant,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            \sprintf('+%d · cagnotte de départ', $montant),
        ));
    }
}
