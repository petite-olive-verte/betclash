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
        $somme = $this->createQueryBuilder('l')
            ->select('SUM(l.amount)')
            ->andWhere('l.participant = :participant')
            ->setParameter('participant', $participant)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $somme;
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
    public function apportsMaisonParCamp(array $outcomeIds): array
    {
        if ([] === $outcomeIds) {
            return [];
        }

        /** @var list<LedgerEntry> $ecritures */
        $ecritures = $this->createQueryBuilder('l')
            ->andWhere('l.referenceType = :camp')
            ->andWhere('l.referenceId IN (:camps)')
            ->andWhere('l.kind IN (:apports)')
            ->setParameter('camp', ReferenceType::Outcome)
            ->setParameter('camps', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $outcomeIds))
            ->setParameter('apports', [LedgerKind::HouseSeed, LedgerKind::HouseBoost])
            ->getQuery()
            ->getResult();

        $apports = [];

        foreach ($ecritures as $ecriture) {
            $camp = $ecriture->getReferenceId()?->toRfc4122();

            if (null === $camp) {
                continue;
            }

            $apports[$camp] = ($apports[$camp] ?? 0) - $ecriture->getAmount();
        }

        return $apports;
    }
}
