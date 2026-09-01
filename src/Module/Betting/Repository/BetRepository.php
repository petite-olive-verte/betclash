<?php

declare(strict_types=1);

namespace App\Module\Betting\Repository;

use App\Module\Betting\Domain\BetStatus;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Core\Entity\Participant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Bet>
 */
final class BetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Bet::class);
    }

    /**
     * Ce qu'un parieur a encore posé sur un marché : c'est cette somme que le
     * plafond de 20 % regarde, et non chaque mise prise à part
     * (doc/06-paris-et-cotes.md §5).
     */
    public function activeStakeOf(Market $market, Participant $participant): int
    {
        $sum = $this->createQueryBuilder('b')
            ->select('SUM(b.amount)')
            ->andWhere('b.market = :market')
            ->andWhere('b.participant = :participant')
            ->andWhere('b.status = :active')
            ->setParameter('market', $market)
            ->setParameter('participant', $participant)
            ->setParameter('active', BetStatus::Active)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $sum;
    }

    /**
     * Ce qu'un parieur a posé sur un marché, retraits et règlements compris —
     * la section « mes mises » de la page marché (MVP-11).
     *
     * Tout y est, y compris ce qui a quitté la cagnotte : le joueur doit
     * pouvoir relire ce qu'il a fait, comme le livre de comptes le garde.
     *
     * @return list<Bet>
     */
    public function of(Market $market, Participant $participant): array
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.market = :market')
            ->andWhere('b.participant = :participant')
            ->setParameter('market', $market)
            ->setParameter('participant', $participant)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les mises encore posées sur un marché, dans l'ordre où elles sont
     * tombées — l'UUID v7 rend cet ordre gratuit.
     *
     * @return list<Bet>
     */
    public function actives(Market $market): array
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.market = :market')
            ->andWhere('b.status = :active')
            ->setParameter('market', $market)
            ->setParameter('active', BetStatus::Active)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Tout ce qu'un joueur a misé dans sa partie, de la plus récente à la plus
     * ancienne — la fiche « Moi » (MVP-17).
     *
     * L'UUID v7 porte l'heure de la pose : l'ordre est gratuit, et il est le
     * bon même pour deux mises de la même seconde.
     *
     * @return list<Bet>
     */
    public function ofPlayer(Participant $participant): array
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.event = :event')
            ->andWhere('b.participant = :participant')
            ->setParameter('event', $participant->getEvent())
            ->setParameter('participant', $participant)
            ->orderBy('b.id', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
