<?php

declare(strict_types=1);

namespace App\Module\Duels\Entity;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\RankingRow;
use App\Module\Duels\Repository\RankingSnapshotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Le classement individuel figé pour la lecture (doc/02-base-de-donnees.md §4).
 *
 * **Cache, pas vérité** : la source reste `duel_duel`, et une ligne d'ici se
 * réécrit entièrement à chaque verdict. Elle existe parce que l'écran maître,
 * les téléphones et le draft du dimanche liraient sinon vingt duels chacun,
 * plusieurs fois par minute.
 *
 * La clé est la paire `(event_id, participant_id)` : un joueur, une ligne, par
 * édition — c'est la base elle-même qui interdit le doublon, pas le service.
 */
#[ORM\Entity(repositoryClass: RankingSnapshotRepository::class)]
#[ORM\Table(name: 'duel_ranking_snapshot')]
#[ORM\Index(name: 'idx_duel_ranking_snapshot_rang', columns: ['event_id', 'rank'])]
class RankingSnapshot
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participant;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $rank = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $points = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $wins = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $losses = 0;

    #[ORM\Column(name: 'legs_for', type: Types::SMALLINT)]
    private int $legsFor = 0;

    #[ORM\Column(name: 'legs_against', type: Types::SMALLINT)]
    private int $legsAgainst = 0;

    /**
     * Une somme de points entiers : le §4 la note `numeric`, mais rien dans le
     * départage ne produit de décimale.
     */
    #[ORM\Column(type: Types::INTEGER)]
    private int $buchholz = 0;

    /**
     * Les points retirés par le commissaire, négatifs, **déjà déduits** de
     * `points` (MVP-26). La colonne existe pour que l'écran puisse dire « 4
     * (−3) » : fondue dans les points, la sanction serait invisible, quand
     * doc/12-glossaire.md la veut publique.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $penalty = 0;

    #[ORM\Column(name: 'computed_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $computedAt;

    public function __construct(Event $event, Participant $participant)
    {
        $this->event = $event;
        $this->participant = $participant;
        $this->computedAt = new \DateTimeImmutable();
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getParticipant(): Participant
    {
        return $this->participant;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function getWins(): int
    {
        return $this->wins;
    }

    public function getLosses(): int
    {
        return $this->losses;
    }

    public function getLegsFor(): int
    {
        return $this->legsFor;
    }

    public function getLegsAgainst(): int
    {
        return $this->legsAgainst;
    }

    public function getLegsDiff(): int
    {
        return $this->legsFor - $this->legsAgainst;
    }

    public function getBuchholz(): int
    {
        return $this->buchholz;
    }

    public function getPenalty(): int
    {
        return $this->penalty;
    }

    public function getComputedAt(): \DateTimeImmutable
    {
        return $this->computedAt;
    }

    /**
     * La ligne calculée s'écrase sur l'ancienne, entière : il n'y a pas de
     * mise à jour partielle d'un classement, seulement un recalcul.
     */
    public function record(RankingRow $row): void
    {
        $this->rank = $row->rank;
        $this->points = $row->points;
        $this->wins = $row->wins;
        $this->losses = $row->losses;
        $this->legsFor = $row->legsFor;
        $this->legsAgainst = $row->legsAgainst;
        $this->buchholz = $row->buchholz;
        $this->penalty = $row->penalty;
        $this->computedAt = new \DateTimeImmutable();
    }
}
