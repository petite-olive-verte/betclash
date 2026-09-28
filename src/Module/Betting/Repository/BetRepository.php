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
     * Les camps que ce parieur tient encore sur ce marché — un par camp où il a
     * au moins une mise active (doc/06-paris-et-cotes.md §5, MVP-10b).
     *
     * Pendant de `activeStakeOf()` : même clause, une projection par camp
     * plutôt qu'une somme. Le plafond demande « combien », la règle du camp
     * demande « sur qui » — et une mise retirée ne tient plus rien, donc elle
     * ne compte ici pas plus que là.
     *
     * Le libellé part avec la projection : c'est lui que le refus montre au
     * parieur, et le relire ensuite ferait une requête de plus par camp.
     *
     * @return array<string, array{label: string, bets: int}> identifiant du camp => son libellé et le nombre de mises encore posées dessus
     */
    public function activeCampsOf(Market $market, Participant $participant): array
    {
        $rows = $this->createQueryBuilder('b')
            ->select('o.id AS id', 'o.label AS label', 'COUNT(b.id) AS bets')
            ->join('b.outcome', 'o')
            ->andWhere('b.market = :market')
            ->andWhere('b.participant = :participant')
            ->andWhere('b.status = :active')
            ->setParameter('market', $market)
            ->setParameter('participant', $participant)
            ->setParameter('active', BetStatus::Active)
            ->groupBy('o.id')
            ->addGroupBy('o.label')
            ->orderBy('o.id', 'ASC')
            ->getQuery()
            ->getResult();

        $camps = [];

        foreach ($rows as $row) {
            $camps[$row['id']->toRfc4122()] = ['label' => $row['label'], 'bets' => $row['bets']];
        }

        return $camps;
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
     * Les mises qui étaient encore dans la cagnotte au règlement — gagnées ou
     * perdues —, dans l'ordre où elles sont tombées.
     *
     * C'est ce que « toutes les mises » de doc/06-paris-et-cotes.md §7 désigne
     * pour une annulation après coup : les retirées, elles, ont quitté la
     * cagnotte avant le coup d'envoi et ont déjà été recréditées ; les rendre
     * une seconde fois paierait deux fois.
     *
     * @return list<Bet>
     */
    public function settled(Market $market): array
    {
        /** @var list<Bet> $bets */
        $bets = $this->createQueryBuilder('b')
            ->andWhere('b.market = :market')
            ->andWhere('b.status IN (:settled)')
            ->setParameter('market', $market)
            ->setParameter('settled', [BetStatus::Won, BetStatus::Lost])
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $bets;
    }

    /**
     * Les mises réellement posées sur ces marchés — tout sauf les retraits —
     * de la plus récente à la plus ancienne, groupées par marché (MVP-18).
     *
     * Pas « les actives » : au règlement chaque mise passe `won` ou `lost`, à
     * l'annulation `refunded`, et le bandeau de l'écran maître se viderait au
     * moment précis où la salle le regarde. Le retrait, lui, en sort — c'est
     * une mise reprise, elle n'est plus dans la cagnotte
     * (doc/06-paris-et-cotes.md §6).
     *
     * Une requête pour tous les marchés d'un tour : le mur en projette vingt.
     *
     * @param list<Market> $markets
     *
     * @return array<string, list<Bet>> identifiant du marché => ses mises
     */
    public function placedOn(array $markets): array
    {
        if ([] === $markets) {
            return [];
        }

        /** @var list<Bet> $bets */
        $bets = $this->createQueryBuilder('b')
            ->andWhere('b.market IN (:markets)')
            ->andWhere('b.status != :withdrawn')
            ->setParameter('markets', $markets)
            ->setParameter('withdrawn', BetStatus::Withdrawn)
            ->orderBy('b.id', 'DESC')
            ->getQuery()
            ->getResult();

        $byMarket = [];

        foreach ($bets as $bet) {
            $byMarket[$bet->getMarket()->getId()->toRfc4122()][] = $bet;
        }

        return $byMarket;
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
