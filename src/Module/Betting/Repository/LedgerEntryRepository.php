<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Core\Entity\Participant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<LedgerEntry>
 */
final class LedgerEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LedgerEntry::class);
    }

    /**
     * Le solde : la somme du livre, jamais une colonne
     * (doc/02-base-de-donnees.md §1). À quarante participants et quelques
     * milliers de lignes, elle est instantanée.
     */
    public function balance(Participant $participant): int
    {
        $sum = $this->createQueryBuilder('l')
            ->select('SUM(l.amount)')
            ->andWhere('l.participant = :participant')
            ->setParameter('participant', $participant)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $sum;
    }

    public function findOneByIdempotencyKey(IdempotencyKey $key): ?LedgerEntry
    {
        return $this->findOneBy(['idempotencyKey' => $key->value]);
    }

    /**
     * Ce que la maison a posé sur chaque camp — amorce et boost — rendu en
     * positif : ses écritures sont des débits, mais ses jetons gonflent bel et
     * bien la cagnotte (doc/02-base-de-donnees.md §10).
     *
     * @param list<Uuid> $outcomeIds
     *
     * @return array<string, int> outcomeId => jetons apportés
     */
    public function houseSeedsByOutcome(array $outcomeIds): array
    {
        if ([] === $outcomeIds) {
            return [];
        }

        /** @var list<LedgerEntry> $entries */
        $entries = $this->createQueryBuilder('l')
            ->andWhere('l.referenceType = :outcomeType')
            ->andWhere('l.referenceId IN (:outcomeIds)')
            ->andWhere('l.kind IN (:seedKinds)')
            ->setParameter('outcomeType', ReferenceType::Outcome)
            ->setParameter('outcomeIds', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $outcomeIds))
            ->setParameter('seedKinds', [LedgerKind::HouseSeed, LedgerKind::HouseBoost])
            ->getQuery()
            ->getResult();

        $seeds = [];

        foreach ($entries as $entry) {
            $outcome = $entry->getReferenceId()?->toRfc4122();

            if (null === $outcome) {
                continue;
            }

            $seeds[$outcome] = ($seeds[$outcome] ?? 0) - $entry->getAmount();
        }

        return $seeds;
    }
}
