<?php

declare(strict_types=1);

namespace App\Module\Games\Repository;

use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Entity\Vote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Vote>
 */
final class VoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Vote::class);
    }

    /**
     * Le bulletin d'un votant sur ce scrutin, du premier au troisième.
     *
     * @return list<Vote>
     */
    public function ballotOf(Phase $phase, Participant $voter): array
    {
        /** @var list<Vote> $votes */
        $votes = $this->createQueryBuilder('v')
            ->andWhere('v.phase = :phase')
            ->andWhere('v.voter = :voter')
            ->setParameter('phase', $phase)
            ->setParameter('voter', $voter)
            ->orderBy('v.rank', 'ASC')
            ->getQuery()
            ->getResult();

        return $votes;
    }

    /**
     * Les rangs récoltés par chaque jeu de ce scrutin, pour le dépouillement.
     *
     * @return array<string, list<int>> identifiant du jeu => rangs reçus
     */
    public function ranksOfPhase(Phase $phase): array
    {
        /** @var list<array{gameId: string, rank: int}> $rows */
        $rows = $this->createQueryBuilder('v')
            ->select('IDENTITY(v.game) AS gameId', 'v.rank AS rank')
            ->andWhere('v.phase = :phase')
            ->setParameter('phase', $phase)
            ->getQuery()
            ->getResult();

        $ranks = [];

        foreach ($rows as $row) {
            $ranks[$row['gameId']][] = $row['rank'];
        }

        return $ranks;
    }

    /**
     * Les points 3·2·1 cumulés par parrain, sur les scrutins **dépouillés** —
     * la matière du classement des créateurs (doc/03-flow-partie.md §8).
     *
     * Un scrutin encore ouvert ne compte pas : ses bulletins sont modifiables
     * jusqu'à la clôture, et les afficher en cours ferait du classement le
     * compteur de votes en direct que le ticket écarte — chacun verrait qui
     * mène avant d'aller voter.
     *
     * Un jeu sans parrain — celui de l'organisateur — n'apporte ses points à
     * personne : la jointure l'écarte d'elle-même.
     *
     * @return array<string, int> identifiant du parrain => points
     */
    public function pointsBySponsor(Event $event): array
    {
        /** @var list<array{sponsorId: string, points: numeric-string|int}> $rows */
        $rows = $this->createQueryBuilder('v')
            ->select('IDENTITY(g.sponsor) AS sponsorId', 'SUM(4 - v.rank) AS points')
            ->innerJoin('v.game', 'g')
            ->innerJoin('v.phase', 'p')
            ->andWhere('v.event = :event')
            ->andWhere('p.status = :closed')
            ->andWhere('g.sponsor IS NOT NULL')
            ->setParameter('event', $event)
            ->setParameter('closed', PhaseStatus::Closed)
            ->groupBy('sponsorId')
            ->getQuery()
            ->getResult();

        $points = [];

        foreach ($rows as $row) {
            $points[$row['sponsorId']] = (int) $row['points'];
        }

        return $points;
    }

    /** Combien ont déposé un bulletin sur ce scrutin — pas pour qui. */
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
