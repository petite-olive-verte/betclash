<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\TeamMatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<TeamMatch>
 */
final class TeamMatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamMatch::class);
    }

    /**
     * Les matchs d'une édition, dans leur ordre de passage.
     *
     * @return list<TeamMatch>
     */
    public function ofEvent(Event $event): array
    {
        /** @var list<TeamMatch> $matches */
        $matches = $this->createQueryBuilder('m')
            ->andWhere('m.event = :event')
            ->setParameter('event', $event)
            ->orderBy('m.number', 'ASC')
            ->getQuery()
            ->getResult();

        return $matches;
    }

    /** Le round robin d'une phase existe-t-il déjà ? */
    public function phaseHasMatches(Phase $phase): bool
    {
        return 0 < (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.phase = :phase')
            ->setParameter('phase', $phase)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Les matchs qu'une phase laisserait tomber si on la fermait maintenant.
     *
     * @return list<TeamMatch>
     */
    public function pendingOfPhase(Phase $phase): array
    {
        /** @var list<TeamMatch> $matches */
        $matches = $this->createQueryBuilder('m')
            ->andWhere('m.phase = :phase')
            ->andWhere('m.status IN (:pending)')
            ->setParameter('phase', $phase)
            ->setParameter('pending', TeamMatchStatus::pending())
            ->orderBy('m.number', 'ASC')
            ->getQuery()
            ->getResult();

        return $matches;
    }

    /**
     * Les matchs qu'une phase laisserait tomber, par leur seul identifiant :
     * c'est tout ce que le desk fait sortir de Teams pour interroger Betting.
     *
     * @return list<string>
     */
    public function pendingIdsOfPhase(Uuid $phaseId): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('m.id')
            ->join('m.phase', 'p')
            ->andWhere('p.id = :phase')
            ->andWhere('m.status IN (:pending)')
            ->setParameter('phase', $phaseId)
            ->setParameter('pending', TeamMatchStatus::pending())
            ->getQuery()
            ->getResult();

        return \array_map(static fn (array $row): string => $row['id']->toRfc4122(), $rows);
    }

    /**
     * Les matchs réglés, dont le classement par équipe se recompte.
     *
     * @return list<TeamMatch>
     */
    public function settledOfEvent(Event $event): array
    {
        /** @var list<TeamMatch> $matches */
        $matches = $this->createQueryBuilder('m')
            ->andWhere('m.event = :event')
            ->andWhere('m.status = :settled')
            ->setParameter('event', $event)
            ->setParameter('settled', TeamMatchStatus::Settled)
            ->orderBy('m.number', 'ASC')
            ->getQuery()
            ->getResult();

        return $matches;
    }
}
