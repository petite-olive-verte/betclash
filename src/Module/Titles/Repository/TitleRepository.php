<?php

declare(strict_types=1);

namespace App\Module\Titles\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Titles\Entity\Title;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Title>
 */
final class TitleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Title::class);
    }

    /**
     * Les titres de l'édition, dans l'ordre où ils se révèlent.
     *
     * @return list<Title>
     */
    public function ofEvent(Event $event): array
    {
        /** @var list<Title> $titles */
        $titles = $this->createQueryBuilder('t')
            ->andWhere('t.event = :event')
            ->setParameter('event', $event)
            ->orderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $titles;
    }
}
