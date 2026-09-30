<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\StaffMember;
use App\Module\Core\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<StaffMember>
 */
final class StaffMemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StaffMember::class);
    }

    /**
     * L'équipe d'une partie, invitations retirées exceptées, dans l'ordre des
     * invitations.
     *
     * @return list<StaffMember>
     */
    public function of(Event $event): array
    {
        /** @var list<StaffMember> $members */
        $members = $this->createQueryBuilder('s')
            ->andWhere('s.event = :event')
            ->andWhere('s.revokedAt IS NULL')
            ->setParameter('event', $event->getId(), UuidType::NAME)
            ->orderBy('s.invitedAt', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $members;
    }

    /**
     * Les invitations qui attendent cette adresse, toutes parties confondues.
     *
     * @return list<StaffMember>
     */
    public function waitingFor(EmailAddress $email): array
    {
        /** @var list<StaffMember> $members */
        $members = $this->createQueryBuilder('s')
            ->andWhere('s.email = :email')
            ->andWhere('s.revokedAt IS NULL')
            ->andWhere('s.acceptedAt IS NULL')
            ->setParameter('email', $email->value)
            ->getQuery()
            ->getResult();

        return $members;
    }

    /**
     * Ce que ce compte tient dans les parties des autres.
     *
     * @return list<StaffMember>
     */
    public function heldBy(User $user): array
    {
        /** @var list<StaffMember> $members */
        $members = $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')
            ->andWhere('s.revokedAt IS NULL')
            ->setParameter('user', $user->getId(), UuidType::NAME)
            ->getQuery()
            ->getResult();

        return $members;
    }

    public function heldIn(Event $event, User $user): ?StaffMember
    {
        foreach ($this->of($event) as $member) {
            if ($member->isHeldBy($user)) {
                return $member;
            }
        }

        return null;
    }
}
