<?php

declare(strict_types=1);

namespace App\Module\Games\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Repository\VoteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne de bulletin : ce votant met ce jeu à ce rang, dans ce scrutin
 * (doc/02-base-de-donnees.md §7).
 *
 * Trois lignes au plus par votant et par scrutin, une par rang. Les deux
 * contraintes d'unicité disent le reste : un rang ne se donne qu'une fois, un
 * jeu ne se classe qu'une fois. L'interdiction de voter pour son propre jeu
 * ne peut pas s'écrire en `CHECK` — elle demande une jointure — et vit donc
 * dans `Service\CastVote` (doc/02-base-de-donnees.md §7, doc/10-securite.md §2).
 *
 * Un bulletin se refait tant que la phase dure : les lignes du votant sont
 * alors supprimées et réécrites. L'append-only est la règle du **livre de
 * comptes**, pas du bulletin.
 */
#[ORM\Entity(repositoryClass: VoteRepository::class)]
#[ORM\Table(name: 'game_vote')]
#[ORM\UniqueConstraint(name: 'uniq_game_vote_rank', columns: ['phase_id', 'voter_id', 'rank'])]
#[ORM\UniqueConstraint(name: 'uniq_game_vote_game', columns: ['phase_id', 'voter_id', 'game_id'])]
class Vote
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Phase::class)]
    #[ORM\JoinColumn(name: 'phase_id', nullable: false, onDelete: 'CASCADE')]
    private Phase $phase;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'voter_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $voter;

    #[ORM\ManyToOne(targetEntity: Game::class)]
    #[ORM\JoinColumn(name: 'game_id', nullable: false, onDelete: 'CASCADE')]
    private Game $game;

    /** 1, 2 ou 3 — soit 3, 2 et 1 points (doc/12-glossaire.md « Vote 3·2·1 »). */
    #[ORM\Column(name: 'rank', type: Types::SMALLINT)]
    private int $rank;

    #[ORM\Column(name: 'cast_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $castAt;

    public function __construct(Phase $phase, Participant $voter, Game $game, int $rank)
    {
        $this->id = Uuid::v7();
        $this->event = $phase->getEvent();
        $this->phase = $phase;
        $this->voter = $voter;
        $this->game = $game;
        $this->rank = $rank;
        $this->castAt = new \DateTimeImmutable();
    }

    /** Le seul accès dont les écrans aient besoin : ce qu'on a classé. */
    public function getGame(): Game
    {
        return $this->game;
    }
}
