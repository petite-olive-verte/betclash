<?php

declare(strict_types=1);

namespace App\Module\Teams\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Domain\TeamRoundState;
use App\Module\Teams\Repository\TeamRoundRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un tour d'équipes : un jeu, et les matchs qui s'y enchaînent (#148,
 * doc/02-base-de-donnees.md §5).
 *
 * Le pendant de `Duels\Entity\Round`. Chaque équipe y joue une fois, et un jeu
 * ne donne qu'un tour : c'est cette ligne qui dit qu'un jeu d'équipe est
 * consommé. Le samedi consomme dans `duel_round`, le dimanche ici, et un jeu
 * n'a qu'un format (#149) : il ne se consomme que d'un côté.
 *
 * Le jeu n'est désigné que par son identifiant : `Games` est un autre module
 * (doc/01-architecture.md §3.4).
 *
 * Le tour naît publié, comme celui du samedi : un aperçu qu'on ne publie pas
 * ne laisse aucune ligne. Il n'a pas de colonne d'état, son état se lit de ses
 * matchs.
 */
#[ORM\Entity(repositoryClass: TeamRoundRepository::class)]
#[ORM\Table(name: 'team_round')]
// La garde de course : deux publications simultanées calculent le même
// numéro, donc l'une des deux le heurte.
#[ORM\UniqueConstraint(name: 'uniq_team_round_number', columns: ['phase_id', 'number'])]
// Un jeu, un tour. La règle vit d'abord dans `UnplayedTeamGames`, qui la dit
// au commissaire avec ses mots. Celui-ci est le filet.
#[ORM\UniqueConstraint(name: 'uniq_team_round_game', columns: ['event_id', 'game_id'])]
class TeamRound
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

    #[ORM\Column(type: Types::SMALLINT)]
    private int $number;

    /** Le jeu du tour, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'game_id', type: UuidType::NAME)]
    private Uuid $gameId;

    /** @var Collection<int, TeamMatch> */
    #[ORM\OneToMany(targetEntity: TeamMatch::class, mappedBy: 'round', cascade: ['persist'])]
    private Collection $matches;

    /** La bataille du tour, quand son jeu se joue au dernier survivant (#278). */
    #[ORM\OneToOne(targetEntity: TeamBattle::class, mappedBy: 'round', cascade: ['persist'])]
    private ?TeamBattle $battle = null;

    #[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $publishedAt;

    public function __construct(Phase $phase, int $number, Uuid $gameId)
    {
        if ($number < 1) {
            throw new InvalidTeamRound(\sprintf('Un tour porte un numéro à partir de 1, pas %d.', $number));
        }

        $this->id = Uuid::v7();
        $this->event = $phase->getEvent();
        $this->phase = $phase;
        $this->number = $number;
        $this->gameId = $gameId;
        $this->matches = new ArrayCollection();
        $this->publishedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getPhase(): Phase
    {
        return $this->phase;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getGameId(): Uuid
    {
        return $this->gameId;
    }

    public function getPublishedAt(): \DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /**
     * Les matchs dans leur ordre de passage. Le tri est fait ici plutôt que
     * par un `OrderBy` Doctrine : une collection encore en mémoire doit sortir
     * comme une collection relue.
     *
     * @return list<TeamMatch>
     */
    public function getMatches(): array
    {
        $matches = $this->matches->toArray();

        \usort($matches, static fn (TeamMatch $a, TeamMatch $b): int => $a->getNumber() <=> $b->getNumber());

        return $matches;
    }

    /**
     * Ce que le desk lit du tour : terminé quand plus rien n'est à jouer, en
     * cours dès qu'un match a quitté l'annonce, publié avant. Un tour vidé par
     * une clôture de phase est terminé.
     */
    public function state(): TeamRoundState
    {
        return match (true) {
            $this->isOver() => TeamRoundState::Closed,
            $this->hasStarted() => TeamRoundState::Running,
            default => TeamRoundState::Published,
        };
    }

    /**
     * Ce qui se joue dans le tour : ses matchs, ou sa bataille (#278). C'est
     * ce que la page des tours compte.
     *
     * @return list<TeamMatch|TeamBattle>
     */
    public function getEncounters(): array
    {
        return null === $this->battle ? $this->getMatches() : [$this->battle];
    }

    public function getBattle(): ?TeamBattle
    {
        return $this->battle;
    }

    /** @internal appelé par `TeamBattle::__construct` */
    public function holdBattle(TeamBattle $battle): void
    {
        $this->battle = $battle;
    }

    /** Plus rien à jouer : chaque match, et la bataille, est réglé ou annulé. */
    public function isOver(): bool
    {
        if (true === $this->battle?->isPending()) {
            return false;
        }

        foreach ($this->matches as $match) {
            if (\in_array($match->getStatus(), TeamMatchStatus::pending(), true)) {
                return false;
            }
        }

        return true;
    }

    /** Un match au moins, ou la bataille, a quitté l'annonce : le tour a commencé. */
    public function hasStarted(): bool
    {
        if (null !== $this->battle && TeamMatchStatus::Announced !== $this->battle->getStatus()) {
            return true;
        }

        foreach ($this->matches as $match) {
            if (TeamMatchStatus::Announced !== $match->getStatus()) {
                return true;
            }
        }

        return false;
    }

    /** @internal appelé par `TeamMatch::__construct` */
    public function addMatch(TeamMatch $match): void
    {
        if (!$this->matches->contains($match)) {
            $this->matches->add($match);
        }
    }
}
