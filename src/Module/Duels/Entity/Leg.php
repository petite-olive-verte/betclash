<?php

declare(strict_types=1);

namespace App\Module\Duels\Entity;

use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une manche d'un duel : qui l'a gagnée, et le score interne au jeu s'il en a
 * un (doc/02-base-de-donnees.md §4).
 *
 * `recorded_by` est le greffier qui a saisi : c'est tout l'audit que garde le
 * MVP (doc/13-tickets.md §1), et il suffit à savoir à qui demander quand un
 * score est contesté le lendemain.
 *
 * La manche est un fait, jamais retouché : le desk annule la dernière et en
 * saisit une autre (MVP-14) plutôt que de corriger celle-ci.
 */
#[ORM\Entity]
#[ORM\Table(name: 'duel_leg')]
#[ORM\UniqueConstraint(name: 'uniq_duel_leg_numero', columns: ['duel_id', 'number'])]
class Leg
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Duel::class, inversedBy: 'legs')]
    #[ORM\JoinColumn(name: 'duel_id', nullable: false, onDelete: 'CASCADE')]
    private Duel $duel;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $number;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'winner_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $winner;

    #[ORM\Column(name: 'score_a', type: Types::INTEGER, nullable: true)]
    private ?int $scoreA;

    #[ORM\Column(name: 'score_b', type: Types::INTEGER, nullable: true)]
    private ?int $scoreB;

    /** Le greffier qui a appuyé sur le bouton. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'recorded_by', nullable: true, onDelete: 'SET NULL')]
    private ?Participant $recordedBy;

    #[ORM\Column(name: 'recorded_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $recordedAt;

    public function __construct(
        Duel $duel,
        int $number,
        Participant $winner,
        ?Participant $recordedBy = null,
        ?int $scoreA = null,
        ?int $scoreB = null,
    ) {
        if ($number < 1) {
            throw new InvalidDuel(\sprintf('Une manche porte un numéro à partir de 1, pas %d.', $number));
        }

        if (!$duel->opposes($winner)) {
            throw new InvalidDuel(\sprintf('« %s » ne joue pas ce duel : il n\'a pas pu en gagner une manche.', $winner->getNickname()));
        }

        $this->id = Uuid::v7();
        $this->duel = $duel;
        $this->number = $number;
        $this->winner = $winner;
        $this->recordedBy = $recordedBy;
        $this->scoreA = $scoreA;
        $this->scoreB = $scoreB;
        $this->recordedAt = new \DateTimeImmutable();
        $duel->addLeg($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDuel(): Duel
    {
        return $this->duel;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getWinner(): Participant
    {
        return $this->winner;
    }

    public function getScoreA(): ?int
    {
        return $this->scoreA;
    }

    public function getScoreB(): ?int
    {
        return $this->scoreB;
    }

    public function getRecordedBy(): ?Participant
    {
        return $this->recordedBy;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
