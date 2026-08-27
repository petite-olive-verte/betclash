<?php

declare(strict_types=1);

namespace App\Module\Duels\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Duel>
 */
final class DuelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Duel::class);
    }

    /**
     * Tous les duels de l'édition, byes compris, du premier tour au dernier :
     * c'est l'histoire dont l'appariement a besoin — « jamais deux fois le
     * même adversaire », « jamais deux fois le même jeu » valent pour le
     * week-end entier (doc/08-appariement-suisse.md §2).
     *
     * Un duel annulé n'en fait pas partie : il n'a pas eu lieu, la paire et le
     * jeu redeviennent disponibles.
     *
     * @return list<Duel>
     */
    public function history(Event $event): array
    {
        /** @var list<Duel> $duels */
        $duels = $this->createQueryBuilder('d')
            ->andWhere('d.event = :event')
            ->andWhere('d.status <> :cancelled')
            ->setParameter('event', $event)
            ->setParameter('cancelled', DuelStatus::Cancelled)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $duels;
    }
}
