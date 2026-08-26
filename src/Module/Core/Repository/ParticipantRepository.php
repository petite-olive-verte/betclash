<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Domain\Nickname;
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
}
