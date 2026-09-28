<?php

declare(strict_types=1);

namespace App\Module\Betting\EventListener;

use App\Module\Admin\Event\PenaltyApplied;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Service\Ledger;
use App\Module\Core\Entity\Participant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Une sanction qui coûte des jetons descend au livre de comptes (MVP-26).
 *
 * Les points, eux, ne franchissent pas cette frontière : ils restent à Duels
 * (doc/10-securite.md §2). La plupart des pénalités ne coûtent rien ici — la
 * sanction de référence est en points — et le handler ne fait alors rien.
 *
 * La clé porte l'identifiant de la sanction, et non celui du sanctionné : une
 * seconde pénalité est un second geste du commissaire, elle doit débiter une
 * seconde fois. Rejouer le même message, lui, n'écrit rien de plus.
 */
#[AsMessageHandler]
final readonly class OnPenaltyApplied
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ledger $ledger,
    ) {
    }

    public function __invoke(PenaltyApplied $penalty): void
    {
        if (0 === $penalty->tokens) {
            return;
        }

        $participant = $this->entityManager->find(Participant::class, $penalty->participantId);

        if (!$participant instanceof Participant) {
            return;
        }

        $this->ledger->append(new LedgerEntry(
            $participant->getEvent(),
            $participant,
            $penalty->tokens,
            LedgerKind::PenaltyTokens,
            IdempotencyKey::penalty($penalty->penaltyId),
            \mb_substr(\sprintf('%d · pénalité : %s', $penalty->tokens, $penalty->reason), 0, 120),
            ReferenceType::Penalty,
            $penalty->penaltyId,
            $penalty->appliedBy,
        ));
    }
}
