<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Participant>
 */
final class ParticipantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Participant::class);
    }

    public function findOneByNickname(Event $event, Nickname $nickname): ?Participant
    {
        return $this->findOneBy(['event' => $event, 'nicknameKey' => $nickname->key]);
    }

    /**
     * Les avatars déjà portés dans la partie, joueurs et spectateurs, sauf
     * celui de `$except` : on garde le sien en changeant de pseudo.
     *
     * @return list<string>
     */
    public function wornAvatars(Event $event, ?Participant $except = null): array
    {
        $query = $this->createQueryBuilder('p')
            ->select('DISTINCT p.avatar')
            ->andWhere('p.event = :event')
            ->setParameter('event', $event);

        if ($except instanceof Participant) {
            $query->andWhere('p.id <> :except')->setParameter('except', $except->getId(), 'uuid');
        }

        /** @var list<string> $avatars */
        $avatars = $query->getQuery()->getSingleColumnResult();

        return $avatars;
    }

    /**
     * Qui est dans le lobby, dans l'ordre d'arrivée : le dernier entré ferme
     * la grille, là où son avatar vient d'apparaître.
     *
     * @return list<Participant>
     */
    public function lobby(Event $event): array
    {
        /** @var list<Participant> $participants */
        $participants = $this->createQueryBuilder('p')
            ->andWhere('p.event = :event')
            ->andWhere('p.status = :active')
            ->setParameter('event', $event)
            ->setParameter('active', ParticipantStatus::Active)
            ->orderBy('p.joinedAt', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $participants;
    }

    /**
     * Qui entre dans l'appariement : les joueurs actifs, dans l'ordre
     * d'arrivée. Un spectateur parie et vote, mais ne joue pas ; un forfait
     * sort du tour suivant.
     *
     * @return list<Participant>
     */
    public function players(Event $event): array
    {
        /** @var list<Participant> $players */
        $players = $this->createQueryBuilder('p')
            ->andWhere('p.event = :event')
            ->andWhere('p.status = :active')
            ->andWhere('p.role = :player')
            ->setParameter('event', $event)
            ->setParameter('active', ParticipantStatus::Active)
            ->setParameter('player', ParticipantRole::Player)
            ->orderBy('p.joinedAt', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $players;
    }

    /**
     * Les spectateurs qui attendent que le greffier les fasse jouer (#264),
     * le premier arrivé d'abord. Aucune, dans une partie qui n'accueille plus :
     * le desk ne propose pas ce que le geste refuserait.
     *
     * @return list<Participant>
     */
    public function playRequests(Event $event): array
    {
        if (!$event->welcomesPlayers()) {
            return [];
        }

        /** @var list<Participant> $requests */
        $requests = $this->createQueryBuilder('p')
            ->andWhere('p.event = :event')
            ->andWhere('p.status = :active')
            ->andWhere('p.role = :spectator')
            ->andWhere('p.playRequestedAt IS NOT NULL')
            ->setParameter('event', $event)
            ->setParameter('active', ParticipantStatus::Active)
            ->setParameter('spectator', ParticipantRole::Spectator)
            ->orderBy('p.playRequestedAt', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $requests;
    }

    /**
     * Tout le monde, forfaits compris, dans l'ordre d'arrivée : c'est la liste
     * du desk (MVP-19).
     *
     * Elle ne filtre pas sur le statut, contrairement au lobby : le
     * commissaire doit voir qui est parti, ne serait-ce que pour ne pas
     * chercher son nom.
     *
     * @return list<Participant>
     */
    public function roster(Event $event): array
    {
        /** @var list<Participant> $participants */
        $participants = $this->createQueryBuilder('p')
            ->andWhere('p.event = :event')
            ->setParameter('event', $event)
            ->orderBy('p.joinedAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $participants;
    }
}
