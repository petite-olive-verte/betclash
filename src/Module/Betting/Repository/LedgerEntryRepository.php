<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Core\Entity\Participant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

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
}
