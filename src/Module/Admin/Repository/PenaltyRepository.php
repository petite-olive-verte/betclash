<?php

declare(strict_types=1);

namespace App\Module\Admin\Repository;

use App\Module\Admin\Entity\Penalty;
use App\Module\Core\Entity\Event;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Penalty>
 */
final class PenaltyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Penalty::class);
    }

    /**
     * Les points retirés, cumulés par joueur — la matière du classement.
     *
     * Un joueur sans sanction n'y figure pas : le classement lit un défaut de
     * zéro, et une ligne à zéro serait un bruit de plus à transporter.
     *
     * @return array<string, int> identifiant du sanctionné => points, négatifs
     */
    public function pointsByParticipant(Event $event): array
    {
        /** @var list<array{participant: string, points: string|int}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.participant) AS participant', 'SUM(p.points) AS points')
            ->andWhere('p.event = :event')
            ->setParameter('event', $event)
            ->groupBy('p.participant')
            ->getQuery()
            ->getResult();

        $points = [];

        foreach ($rows as $row) {
            $points[$row['participant']] = (int) $row['points'];
        }

        return $points;
    }

    /**
     * Les sanctions d'une édition, de la plus ancienne à la plus récente —
     * l'UUID v7 rend cet ordre gratuit.
     *
     * @return list<Penalty>
     */
    public function ofEvent(Event $event): array
    {
        /** @var list<Penalty> $penalties */
        $penalties = $this->createQueryBuilder('p')
            ->andWhere('p.event = :event')
            ->setParameter('event', $event)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $penalties;
    }
}
