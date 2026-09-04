<?php

declare(strict_types=1);

namespace App\Module\Teams\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Team>
 */
final class TeamRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Team::class);
    }

    /**
     * Les équipes d'une édition, dans l'ordre où le mur les range : par rang
     * du capitaine, donc dans l'ordre du classement au moment de la création.
     *
     * @return list<Team>
     */
    public function ofEvent(Event $event): array
    {
        /** @var list<Team> $teams */
        $teams = $this->createQueryBuilder('t')
            ->andWhere('t.event = :event')
            ->setParameter('event', $event)
            ->orderBy('t.seed', 'ASC')
            ->getQuery()
            ->getResult();

        return $teams;
    }
}
