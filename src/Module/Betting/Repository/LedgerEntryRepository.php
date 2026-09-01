<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Core\Entity\Event;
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

    /**
     * Le net des paris de chaque parieur — la matière du classement des
     * parieurs (doc/02-base-de-donnees.md §10).
     *
     * Quatre natures d'écriture seulement : la mise, le retrait, le gain et
     * le remboursement. Ni les jetons de départ, ni la prime de duel gagné,
     * sans quoi le champion des duels serait mécaniquement meilleur parieur.
     *
     * La maison n'y entre pas : ses écritures n'ont pas de participant, et un
     * groupe sur `NULL` serait une ligne fantôme en tête du classement.
     *
     * @return array<string, int> identifiant du parieur => net de ses paris
     */
    public function bettingNets(Event $event): array
    {
        /** @var list<array{participant: string, net: string|int}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.participant) AS participant', 'SUM(l.amount) AS net')
            ->andWhere('l.event = :event')
            ->andWhere('l.participant IS NOT NULL')
            ->andWhere('l.kind IN (:betKinds)')
            ->setParameter('event', $event)
            ->setParameter('betKinds', [
                LedgerKind::BetStake,
                LedgerKind::BetWithdrawn,
                LedgerKind::BetPayout,
                LedgerKind::BetRefund,
            ])
            ->groupBy('l.participant')
            ->getQuery()
            ->getResult();

        $nets = [];

        foreach ($rows as $row) {
            $nets[$row['participant']] = (int) $row['net'];
        }

        return $nets;
    }
}
