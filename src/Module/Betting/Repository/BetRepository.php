<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Bet>
 */
final class BetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bet::class);
    }

    /**
     * Les mises encore posées sur un marché, dans l'ordre où elles sont
     * tombées — l'UUID v7 rend cet ordre gratuit.
     *
     * @return list<Bet>
     */
    public function actives(Market $market): array
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.market = :market')
            ->andWhere('b.status = :active')
            ->setParameter('market', $market)
            ->setParameter('active', BetStatus::Active)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
