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
     * Ce que le greffier a devant lui, rangé par terrain (MVP-14, artboard
     * « Desk · Liste greffier »).
     *
     * Par terrain, parce que c'est ainsi qu'on circule dans la salle — on va
     * d'une table à la suivante, pas d'un numéro de tour au suivant. Les tours
     * peuvent se chevaucher (doc/03-flow-partie.md §4) : deux vagues à la fois
     * sous les mêmes terrains est le cas normal, pas l'exception.
     *
     * Rien n'en sort, pas même un tour clos : l'onglet « terminés » est ce que
     * le greffier rouvre quand un joueur conteste un score une heure plus
     * tard. Un week-end tient en une vingtaine de lignes.
     *
     * @return list<Duel>
     */
    public function onTables(Event $event): array
    {
        /** @var list<Duel> $duels */
        $duels = $this->createQueryBuilder('d')
            ->innerJoin('d.round', 'r')
            ->andWhere('d.event = :event')
            ->setParameter('event', $event)
            ->orderBy('d.tableLabel', 'ASC')
            ->addOrderBy('r.number', 'ASC')
            ->getQuery()
            ->getResult();

        return $duels;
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
