<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<User>
 */
final class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findOneByEmail(EmailAddress $email): ?User
    {
        return $this->findOneBy(['email' => $email->value]);
    }
}
