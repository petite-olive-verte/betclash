<?php

declare(strict_types=1);

namespace App\Module\Duels\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Entity\RankingSnapshot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RankingSnapshot>
 */
final class RankingSnapshotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RankingSnapshot::class);
    }

    /**
     * Le classement individuel de l'édition, du premier au dernier.
     *
     * Les ex æquo se rangent par identifiant, comme dans le calcul : l'ordre
     * lu doit être celui qui a été écrit, sinon deux joueurs à égalité
     * échangeraient leur ligne à chaque rafraîchissement de l'écran maître.
     *
     * @return list<RankingSnapshot>
     */
    public function individual(Event $event): array
    {
        /** @var list<RankingSnapshot> $rows */
        $rows = $this->createQueryBuilder('s')
            ->andWhere('s.event = :event')
            ->setParameter('event', $event)
            ->orderBy('s.rank', 'ASC')
            ->addOrderBy('s.participant', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
