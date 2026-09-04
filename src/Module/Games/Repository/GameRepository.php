<?php

declare(strict_types=1);

namespace App\Module\Games\Repository;

use App\Module\Core\Entity\Event;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Game>
 */
final class GameRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Game::class);
    }

    /**
     * Les jeux retenus au catalogue pour un format donné, par ordre
     * alphabétique — celui sous lequel le commissaire les connaît.
     *
     * @return list<Game>
     */
    public function approved(Event $event, GameFormat $format): array
    {
        return $this->approvedIn($event, \array_values(\array_filter(
            GameFormat::cases(),
            static fn (GameFormat $candidate): bool => GameFormat::Duel === $format
                ? $candidate->fitsDuel()
                : $candidate->fitsTeam(),
        )));
    }

    /**
     * Les jeux retenus au catalogue parmi ces formats. C'est par là que passe
     * la portée d'un scrutin, qui n'a pas un format mais une liste (MVP-23).
     *
     * @param list<GameFormat> $formats
     *
     * @return list<Game>
     */
    public function approvedIn(Event $event, array $formats): array
    {
        /** @var list<Game> $games */
        $games = $this->createQueryBuilder('g')
            ->andWhere('g.event = :event')
            ->andWhere('g.status = :approved')
            ->andWhere('g.format IN (:formats)')
            ->setParameter('event', $event)
            ->setParameter('approved', GameStatus::Approved)
            ->setParameter('formats', $formats)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $games;
    }
}
