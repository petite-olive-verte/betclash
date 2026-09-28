<?php

declare(strict_types=1);

namespace App\Module\Admin\Entity;

use App\Module\Admin\Domain\Exception\InvalidPenalty;
use App\Module\Admin\Repository\PenaltyRepository;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une sanction du commissaire : des points retirés, motivés et publics
 * (doc/02-base-de-donnees.md §9, doc/12-glossaire.md).
 *
 * Les points sont l'essentiel — la sanction de référence du match arrangé est
 * `duels.fixed_match_penalty`, soit −3. Les jetons sont rares et facultatifs ;
 * quand il y en a, ils partent au livre de comptes par une écriture
 * `penalty_tokens`, jamais d'ici : le livre appartient à Betting.
 *
 * La ligne ne se réécrit pas. Une sanction levée serait une seconde ligne, de
 * signe contraire — le MVP n'en a pas besoin, et personne ne l'a demandée.
 */
#[ORM\Entity(repositoryClass: PenaltyRepository::class)]
#[ORM\Table(name: 'admin_penalty')]
#[ORM\Index(name: 'idx_admin_penalty_participant', columns: ['event_id', 'participant_id'])]
class Penalty
{
    /** La largeur du motif : de quoi expliquer, pas de quoi plaider. */
    private const int REASON_MAX = 500;

    /** UUID v7 : l'ordre des identifiants est l'ordre du temps. */
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participant;

    /** Négatifs, toujours : une pénalité ne donne pas de points. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $points;

    /** Négatifs eux aussi, et nuls la plupart du temps. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $tokens;

    #[ORM\Column(type: Types::TEXT)]
    private string $reason;

    /** Le duel qui l'a provoquée, quand il y en a un. */
    #[ORM\Column(name: 'related_duel_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $relatedDuelId;

    /** Qui a sanctionné : `doc/02-base-de-donnees.md` §9 ne l'accepte pas vide. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'applied_by', nullable: false, onDelete: 'CASCADE')]
    private Participant $appliedBy;

    #[ORM\Column(name: 'applied_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $appliedAt;

    public function __construct(
        Participant $participant,
        int $points,
        int $tokens,
        string $reason,
        Participant $appliedBy,
        ?Uuid $relatedDuelId = null,
    ) {
        $reason = \trim($reason);

        if ('' === $reason) {
            throw new InvalidPenalty('Une pénalité sans motif ne se justifie pas : dis pourquoi.');
        }

        if ($points > 0 || $tokens > 0) {
            throw new InvalidPenalty('Une pénalité retire : ses points et ses jetons sont négatifs ou nuls.');
        }

        if (0 === $points && 0 === $tokens) {
            throw new InvalidPenalty('Une pénalité qui ne retire rien n\'a rien à écrire.');
        }

        if (!$appliedBy->getEvent()->getId()->equals($participant->getEvent()->getId())) {
            throw new InvalidPenalty('Le signataire d\'une pénalité est de la même partie que le sanctionné.');
        }

        $this->id = Uuid::v7();
        $this->event = $participant->getEvent();
        $this->participant = $participant;
        $this->points = $points;
        $this->tokens = $tokens;
        $this->reason = \mb_substr($reason, 0, self::REASON_MAX);
        $this->appliedBy = $appliedBy;
        $this->relatedDuelId = $relatedDuelId;
        $this->appliedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getParticipant(): Participant
    {
        return $this->participant;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function getTokens(): int
    {
        return $this->tokens;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getRelatedDuelId(): ?Uuid
    {
        return $this->relatedDuelId;
    }

    public function getAppliedBy(): Participant
    {
        return $this->appliedBy;
    }

    public function getAppliedAt(): \DateTimeImmutable
    {
        return $this->appliedAt;
    }
}
