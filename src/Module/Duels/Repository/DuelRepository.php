<?php

declare(strict_types=1);

namespace App\Module\Duels\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelOutcome;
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
     * Les duels d'un joueur, du plus récent au plus ancien (MVP-16).
     *
     * Tous ses duels, pas seulement celui du tour en cours : c'est la règle
     * de `Duels\Domain\DuelFocus` qui choisit lequel prend son écran, et elle
     * a besoin de les voir ensemble — deux vagues peuvent se chevaucher
     * (doc/03-flow-partie.md §4).
     *
     * Un duel annulé n'en est pas : il n'a pas eu lieu, et le joueur attend
     * celui qu'on rejoue.
     *
     * @return list<Duel>
     */
    public function forPlayer(Participant $participant): array
    {
        /** @var list<Duel> $duels */
        $duels = $this->createQueryBuilder('d')
            ->innerJoin('d.round', 'r')
            ->andWhere('d.event = :event')
            ->andWhere('d.participantA = :player OR d.participantB = :player')
            ->andWhere('d.status <> :cancelled')
            ->setParameter('event', $participant->getEvent())
            ->setParameter('player', $participant)
            ->setParameter('cancelled', DuelStatus::Cancelled)
            ->orderBy('r.number', 'DESC')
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

    /**
     * Les duels réglés, tels que le classement les lit
     * (`Duels\Domain\IndividualRanking`).
     *
     * C'est ici que les entités deviennent des faits : le calcul est pur, il
     * ne connaît que des identifiants et des nombres
     * (doc/01-architecture.md §3.3).
     *
     * Un bye n'en est pas — sans adversaire, il n'a ni manches ni points à
     * donner — et un duel dont le vainqueur manque non plus : ce serait une
     * ligne à moitié écrite, pas un résultat.
     *
     * @return list<DuelOutcome>
     */
    public function outcomes(Event $event): array
    {
        /** @var list<Duel> $settled */
        $settled = $this->createQueryBuilder('d')
            ->andWhere('d.event = :event')
            ->andWhere('d.status = :settled')
            ->andWhere('d.participantB IS NOT NULL')
            ->andWhere('d.winner IS NOT NULL')
            ->setParameter('event', $event)
            ->setParameter('settled', DuelStatus::Settled)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();

        $outcomes = [];

        foreach ($settled as $duel) {
            $winner = $duel->getWinner();
            $opponent = $duel->getParticipantB();

            \assert($winner instanceof Participant && $opponent instanceof Participant);

            $winnerIsA = $winner->getId()->equals($duel->getParticipantA()->getId());

            $outcomes[] = new DuelOutcome(
                $winner->getId()->toRfc4122(),
                ($winnerIsA ? $opponent : $duel->getParticipantA())->getId()->toRfc4122(),
                $winnerIsA ? $duel->getScoreA() : $duel->getScoreB(),
                $winnerIsA ? $duel->getScoreB() : $duel->getScoreA(),
                $winnerIsA ? $duel->getPointsA() : $duel->getPointsB(),
                $winnerIsA ? $duel->getPointsB() : $duel->getPointsA(),
            );
        }

        return $outcomes;
    }
}
