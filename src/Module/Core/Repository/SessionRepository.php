<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Session>
 */
final class SessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Session::class);
    }

    /**
     * La session vivante que désigne un cookie. On ne cherche jamais par le
     * jeton lui-même : la base n'en connaît que l'empreinte.
     */
    public function findActiveByTokenHash(string $tokenHash): ?Session
    {
        return $this->findOneBy(['tokenHash' => $tokenHash, 'revokedAt' => null]);
    }

    /**
     * Les sessions encore ouvertes d'un participant. Il n'y en a qu'une en
     * temps normal ; il peut en rester plusieurs si un ancien téléphone n'a
     * jamais été révoqué (doc/05-flow-invitation.md §5.1).
     *
     * @return list<Session>
     */
    public function activeOf(Participant $participant): array
    {
        /** @var list<Session> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->andWhere('s.participant = :participant')
            ->andWhere('s.revokedAt IS NULL')
            ->setParameter('participant', $participant)
            ->getQuery()
            ->getResult();

        return $sessions;
    }

    /**
     * Les sessions dont le desk a été ouvert par cette invitation (#174).
     *
     * @return list<Session>
     */
    public function promotedBy(Uuid $staffMemberId): array
    {
        /** @var list<Session> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->andWhere('s.staffMemberId = :member')
            ->setParameter('member', $staffMemberId, UuidType::NAME)
            ->getQuery()
            ->getResult();

        return $sessions;
    }

    /**
     * Les sessions encore ouvertes des téléphones de cette partie : celles que
     * la suppression de la partie ferme (#253).
     *
     * @return list<Session>
     */
    public function activeIn(Event $event): array
    {
        /** @var list<Session> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->join('s.participant', 'p')
            ->andWhere('p.event = :event')
            ->andWhere('s.revokedAt IS NULL')
            ->setParameter('event', $event)
            ->getQuery()
            ->getResult();

        return $sessions;
    }

    /**
     * Les téléphones de cette partie qui tiennent le desk par le mot de passe
     * commissaire (#246), et non par le pont.
     *
     * @return list<Session>
     */
    public function promotedByPasswordIn(Event $event): array
    {
        /** @var list<Session> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->join('s.participant', 'p')
            ->andWhere('p.event = :event')
            ->andWhere('s.staffByPassword = true')
            ->setParameter('event', $event)
            ->getQuery()
            ->getResult();

        return $sessions;
    }
}
