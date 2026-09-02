<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Phase;
use App\Module\Duels\Contract\PendingDuelsReaderInterface;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que Duels laisse compter au desk avant une clôture de phase (MVP-19).
 *
 * Une phase qu'on ne retrouve pas ne fait rien tomber : zéro. C'est ce qui
 * évite d'annoncer une perte au commissaire pour une phase qui n'existe plus.
 */
final readonly class PendingDuelsReader implements PendingDuelsReaderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DuelRepository $duels,
    ) {
    }

    public function pendingDuelIds(Uuid $phaseId): array
    {
        $phase = $this->entityManager->find(Phase::class, $phaseId);

        if (!$phase instanceof Phase) {
            return [];
        }

        return \array_map(
            static fn (Duel $duel): string => $duel->getId()->toRfc4122(),
            $this->duels->unplayedOfPhase($phase),
        );
    }
}
