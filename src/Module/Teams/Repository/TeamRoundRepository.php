<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Entity\TeamRound;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeamRound>
 */
final class TeamRoundRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamRound::class);
    }

    /**
     * Les tours d'équipes d'une partie, du premier au dernier : c'est la liste
     * que le desk a sous les yeux.
     *
     * @return list<TeamRound>
     */
    public function of(Event $event): array
    {
        /** @var list<TeamRound> $rounds */
        $rounds = $this->createQueryBuilder('r')
            ->andWhere('r.event = :event')
            ->setParameter('event', $event)
            ->orderBy('r.number', 'ASC')
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    /** Le numéro du dernier tour posé, 0 quand la partie n'en a encore aucun. */
    public function lastNumber(Event $event): int
    {
        /** @var int|null $last */
        $last = $this->createQueryBuilder('r')
            ->select('MAX(r.number)')
            ->andWhere('r.event = :event')
            ->setParameter('event', $event)
            ->getQuery()
            ->getSingleScalarResult();

        return $last ?? 0;
    }
}
