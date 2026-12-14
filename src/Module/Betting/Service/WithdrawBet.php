<?php

declare(strict_types=1);

namespace App\Module\Betting\Service;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Event\BetWithdrawn;
use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Reprendre ses jetons tant que le guichet est ouvert
 * (doc/06-paris-et-cotes.md §6).
 *
 * Rien ne s'efface : la mise garde sa ligne, passe `withdrawn`, et le livre
 * reçoit le crédit exact de ce qu'il avait débité. Changer d'avis, c'est
 * retirer puis reposer — deux mouvements, une trace complète.
 *
 * Le même verrou que la pose : les écritures d'un joueur se suivent, elles ne
 * se croisent pas.
 */
final readonly class WithdrawBet
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ledger $ledger,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Bet $bet, Participant $participant): void
    {
        $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use ($bet, $participant): void {
                $entityManager->lock($participant, LockMode::PESSIMISTIC_WRITE);

                // Le participant vient de la session, jamais du formulaire :
                // le rapprocher ici est la dernière barrière (doc/10-securite.md).
                if (!$bet->getParticipant()->getId()->equals($participant->getId())) {
                    throw BetRefused::notYourBet();
                }

                if (!$bet->getMarket()->acceptsBets()) {
                    throw BetRefused::marketClosed($bet->getMarket()->getSubjectType());
                }

                if (BetStatus::Active !== $bet->getStatus()) {
                    throw BetRefused::betAlreadyLeftThePool();
                }

                $bet->withdraw();

                $this->ledger->append(new LedgerEntry(
                    $bet->getEvent(),
                    $participant,
                    $bet->getAmount(),
                    LedgerKind::BetWithdrawn,
                    IdempotencyKey::withdrawal($bet->getId()),
                    \sprintf('+%d · mise retirée sur %s', $bet->getAmount(), $bet->getOutcome()->getLabel()),
                    ReferenceType::Bet,
                    $bet->getId(),
                    $participant->getId(),
                ));

                $entityManager->flush();
            },
        );

        $this->bus->dispatch(new BetWithdrawn(
            $bet->getId(),
            $bet->getMarket()->getId(),
            $bet->getEvent()->getId(),
            $bet->getOutcome()->getId(),
            $participant->getId(),
            $bet->getAmount(),
        ));
    }
}
