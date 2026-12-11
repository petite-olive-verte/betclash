<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Entity\SloganVote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SloganVote>
 */
final class SloganVoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SloganVote::class);
    }

    /**
     * Le bulletin d'un votant, de la première place à la troisième.
     *
     * @return list<SloganVote>
     */
    public function ballotOf(Phase $phase, Participant $voter): array
    {
        /* @var list<SloganVote> */
        return $this->createQueryBuilder('v')
            ->andWhere('v.phase = :phase')
            ->andWhere('v.voter = :voter')
            ->setParameter('phase', $phase)
            ->setParameter('voter', $voter)
            ->orderBy('v.rank', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les places données à chaque équipe, par identifiant d'équipe.
     *
     * @return array<string, list<int>>
     */
    public function ranksOfPhase(Phase $phase): array
    {
        /** @var list<array{teamId: string, rank: int|string}> $rows */
        $rows = $this->createQueryBuilder('v')
            ->select('IDENTITY(v.team) AS teamId', 'v.rank AS rank')
            ->andWhere('v.phase = :phase')
            ->setParameter('phase', $phase)
            ->getQuery()
            ->getResult();

        $ranks = [];

        foreach ($rows as $row) {
            $ranks[$row['teamId']][] = (int) $row['rank'];
        }

        return $ranks;
    }

    public function votersOf(Phase $phase): int
    {
        return (int) $this->createQueryBuilder('v')
            ->select('COUNT(DISTINCT v.voter)')
            ->andWhere('v.phase = :phase')
            ->setParameter('phase', $phase)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Efface le bulletin d'un votant : il va être réécrit. */
    public function clearBallotOf(Phase $phase, Participant $voter): void
    {
        $this->createQueryBuilder('v')
            ->delete()
            ->andWhere('v.phase = :phase')
            ->andWhere('v.voter = :voter')
            ->setParameter('phase', $phase)
            ->setParameter('voter', $voter)
            ->getQuery()
            ->execute();
    }
}
