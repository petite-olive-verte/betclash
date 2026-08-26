<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Market>
 */
final class MarketRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Market::class);
    }

    /**
     * Le marché d'un sujet, s'il existe déjà : un `DuelAnnounced` redistribué
     * ne doit pas ouvrir un second marché sur le même duel.
     */
    public function findOneBySubject(SubjectType $subjectType, Uuid $subjectId, MarketKind $kind): ?Market
    {
        return $this->findOneBy([
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'kind' => $kind,
        ]);
    }
}
