<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Core\Entity\Event;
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

    /**
     * Les marchés d'une poignée de sujets, d'un coup : c'est ce que la grille
     * du joueur demande — vingt duels, une requête.
     *
     * @param list<Uuid> $subjectIds
     *
     * @return array<string, Market> identifiant du sujet => son marché
     */
    public function ofSubjects(Event $event, SubjectType $subjectType, array $subjectIds, MarketKind $kind): array
    {
        if ([] === $subjectIds) {
            return [];
        }

        /** @var list<Market> $markets */
        $markets = $this->createQueryBuilder('m')
            ->andWhere('m.event = :event')
            ->andWhere('m.subjectType = :subjectType')
            ->andWhere('m.subjectId IN (:subjectIds)')
            ->andWhere('m.kind = :kind')
            ->setParameter('event', $event)
            ->setParameter('subjectType', $subjectType)
            ->setParameter('subjectIds', $subjectIds)
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getResult();

        $bySubject = [];

        foreach ($markets as $market) {
            $bySubject[$market->getSubjectId()->toRfc4122()] = $market;
        }

        return $bySubject;
    }
}
