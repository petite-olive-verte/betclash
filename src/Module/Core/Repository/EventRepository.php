<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<Event>
 */
final class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    public function findOneBySlug(string $slug): ?Event
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Les parties d'un organisateur, la plus récente d'abord (#170). Les
     * archives d'une relance n'en sont pas : la carte montre la partie
     * vivante de la lignée.
     *
     * @return list<Event>
     */
    public function ownedBy(User $owner): array
    {
        /** @var list<Event> $events */
        $events = $this->createQueryBuilder('e')
            ->andWhere('e.owner = :owner')
            ->andWhere('e.status <> :archived')
            ->setParameter('owner', $owner->getId(), UuidType::NAME)
            ->setParameter('archived', EventStatus::Archived)
            ->orderBy('e.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $events;
    }

    /**
     * Les parties qu'un organisateur a créées depuis un instant, la plus
     * ancienne d'abord : ce que guette `betclash:playtest:attend`. Celles de
     * `seed` et de `playtest` n'ont pas d'organisateur, et n'en sont pas.
     *
     * @return list<Event>
     */
    public function ownedSince(\DateTimeImmutable $since): array
    {
        /** @var list<Event> $events */
        $events = $this->createQueryBuilder('e')
            ->andWhere('e.owner IS NOT NULL')
            ->andWhere('e.createdAt >= :since')
            ->setParameter('since', $since)
            ->orderBy('e.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $events;
    }

    public function findOneByJoinCode(JoinCode $code): ?Event
    {
        return $this->findOneBy(['joinCode' => $code->value]);
    }
}
