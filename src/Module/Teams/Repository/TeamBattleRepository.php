<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\TeamBattle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<TeamBattle>
 */
final class TeamBattleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamBattle::class);
    }

    /**
     * Les batailles d'une partie, dans l'ordre de leurs tours.
     *
     * @return list<TeamBattle>
     */
    public function ofEvent(Event $event): array
    {
        /* @var list<TeamBattle> */
        return $this->createQueryBuilder('b')
            ->join('b.round', 'r')
            ->andWhere('b.event = :event')
            ->setParameter('event', $event->getId(), 'uuid')
            ->orderBy('r.number', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Celles qui se sont réglées : le classement les compte.
     *
     * @return list<TeamBattle>
     */
    public function settledOfEvent(Event $event): array
    {
        return \array_values(\array_filter(
            $this->ofEvent($event),
            static fn (TeamBattle $battle): bool => TeamMatchStatus::Settled === $battle->getStatus(),
        ));
    }

    /**
     * Les identifiants de celles d'une phase qui attendent leur survivant :
     * la page Direction les compte dans ce que la clôture annulera.
     *
     * @return list<string>
     */
    public function pendingIdsOfPhase(Uuid $phaseId): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->createQueryBuilder('b')
            ->select('b.id')
            ->join('b.phase', 'p')
            ->andWhere('p.id = :phase')
            ->andWhere('b.status IN (:pending)')
            ->setParameter('phase', $phaseId)
            ->setParameter('pending', TeamMatchStatus::pending())
            ->getQuery()
            ->getResult();

        return \array_map(static fn (array $row): string => $row['id']->toRfc4122(), $rows);
    }

    /**
     * Celles d'une phase qui attendent encore leur survivant.
     *
     * @return list<TeamBattle>
     */
    public function pendingOfPhase(Phase $phase): array
    {
        /* @var list<TeamBattle> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.phase = :phase')
            ->andWhere('b.status IN (:pending)')
            ->setParameter('phase', $phase->getId(), 'uuid')
            ->setParameter('pending', \array_map(static fn (TeamMatchStatus $status): string => $status->value, TeamMatchStatus::pending()))
            ->getQuery()
            ->getResult();
    }
}
