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
        return $this->approvedIn($event, [$format]);
    }

    /**
     * Tout le catalogue retenu, tous formats confondus — ce que le desk lit
     * avant le lancement (MVP-23b, #98).
     *
     * @return list<Game>
     */
    public function catalogue(Event $event): array
    {
        return $this->approvedIn($event, GameFormat::cases());
    }

    /**
     * Les jeux que le desk a sortis du catalogue. Ils gardent leur nom, que
     * `uniq_game_game_name` réserve : c'est de cette liste qu'on les remet
     * (MVP-23b, #98).
     *
     * @return list<Game>
     */
    public function retired(Event $event): array
    {
        return $this->ofStatus($event, GameStatus::Retired);
    }

    /**
     * Les jeux proposés et retenus : ce qu'un catalogue emporte quand on le
     * recopie dans une partie relancée (#147).
     *
     * Ni les refusés ni les retirés : le commissaire les a écartés, et l'entité
     * n'offre aucun moyen de reproduire ces deux états sans réécrire leur date
     * d'arbitrage.
     *
     * @return list<Game>
     */
    public function proposedAndApproved(Event $event): array
    {
        /** @var list<Game> $games */
        $games = $this->createQueryBuilder('g')
            ->andWhere('g.event = :event')
            ->andWhere('g.status IN (:statuses)')
            ->setParameter('event', $event)
            ->setParameter('statuses', [GameStatus::Proposed, GameStatus::Approved])
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $games;
    }

    /**
     * Le jeu de ce nom, **quel que soit son statut**.
     *
     * Tous les statuts, parce que c'est `uniq_game_game_name` que ça sert à
     * devancer : chercher parmi les seuls jeux retenus laisserait la violation
     * d'unicité remonter de Postgres pour un nom tenu par un jeu retiré.
     */
    public function named(Event $event, string $name): ?Game
    {
        return $this->findOneBy(['event' => $event, 'name' => $name]);
    }

    /**
     * @return list<Game>
     */
    private function ofStatus(Event $event, GameStatus $status): array
    {
        /** @var list<Game> $games */
        $games = $this->createQueryBuilder('g')
            ->andWhere('g.event = :event')
            ->andWhere('g.status = :status')
            ->setParameter('event', $event)
            ->setParameter('status', $status)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $games;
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
