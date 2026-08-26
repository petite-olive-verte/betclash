<?php

declare(strict_types=1);

namespace App\Module\Core\Repository;

use App\Module\Core\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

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
}
