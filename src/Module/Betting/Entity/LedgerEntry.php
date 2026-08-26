<?php

declare(strict_types=1);

namespace App\Module\Betting\Entity;

use App\Module\Betting\Domain\Exception\InvalidLedgerEntry;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne du livre de comptes : **append-only**. Le solde d'un participant
 * n'existe nulle part ailleurs que dans la somme de ces lignes
 * (doc/01-architecture.md §1, doc/02-base-de-donnees.md §7).
 *
 * Un `UPDATE` ou un `DELETE` est refusé par un trigger PostgreSQL — voir
 * `Persistence\LedgerGuard` : l'entité n'expose aucun mutateur, la base
 * n'accepte aucune réécriture. Corriger, c'est écrire une ligne de plus.
 */
#[ORM\Entity(repositoryClass: LedgerEntryRepository::class)]
#[ORM\Table(name: 'bet_ledger_entry')]
#[ORM\UniqueConstraint(name: 'uniq_bet_ledger_entry_idempotency', columns: ['idempotency_key'])]
#[ORM\Index(name: 'idx_bet_ledger_entry_participant', columns: ['participant_id', 'event_id'])]
#[ORM\Index(name: 'idx_bet_ledger_entry_reference', columns: ['event_id', 'reference_type', 'reference_id'])]
class LedgerEntry
{
    /** La largeur du memo : c'est une ligne de feed, pas un récit. */
    private const int MEMO_MAX = 120;

    /** UUID v7 : l'ordre des identifiants est l'ordre du temps. */
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    /** Null, c'est la maison : elle apporte l'amorce et les centimes d'arrondi. */
    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: true, onDelete: 'CASCADE')]
    private ?Participant $participant;

    /** Signé, en jetons entiers. Jamais de décimales, jamais zéro. */
    #[ORM\Column]
    private int $amount;

    #[ORM\Column(length: 32, enumType: LedgerKind::class)]
    private LedgerKind $kind;

    #[ORM\Column(name: 'reference_type', length: 32, nullable: true, enumType: ReferenceType::class)]
    private ?ReferenceType $referenceType;

    #[ORM\Column(name: 'reference_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $referenceId;

    #[ORM\Column(name: 'idempotency_key', length: 80)]
    private string $idempotencyKey;

    #[ORM\Column(length: 120)]
    private string $memo;

    /** Qui a déclenché le mouvement, quand ce n'est pas le jeu lui-même. */
    #[ORM\Column(name: 'created_by', type: UuidType::NAME, nullable: true)]
    private ?Uuid $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Event $event,
        ?Participant $participant,
        int $amount,
        LedgerKind $kind,
        IdempotencyKey $idempotencyKey,
        string $memo,
        ?ReferenceType $referenceType = null,
        ?Uuid $referenceId = null,
        ?Uuid $createdBy = null,
    ) {
        if (0 === $amount) {
            throw new InvalidLedgerEntry('Un mouvement de zéro jeton n\'a rien à écrire.');
        }

        $signe = $kind->sign();

        if (0 !== $signe && $signe !== ($amount <=> 0)) {
            throw new InvalidLedgerEntry(\sprintf('Un mouvement « %s » ne peut pas valoir %+d jetons.', $kind->value, $amount));
        }

        if ($kind->isHouse() !== (null === $participant)) {
            throw new InvalidLedgerEntry(\sprintf($kind->isHouse() ? 'Un mouvement « %s » appartient à la maison : il n\'a pas de participant.' : 'Un mouvement « %s » a besoin de son participant.', $kind->value));
        }

        if (null !== $participant && !$participant->getEvent()->getId()->equals($event->getId())) {
            throw new InvalidLedgerEntry('Une écriture reste dans l\'évènement de son participant.');
        }

        if (\mb_strlen($memo) > self::MEMO_MAX) {
            throw new InvalidLedgerEntry(\sprintf('Le memo dépasse %d caractères.', self::MEMO_MAX));
        }

        $this->id = Uuid::v7();
        $this->event = $event;
        $this->participant = $participant;
        $this->amount = $amount;
        $this->kind = $kind;
        $this->idempotencyKey = $idempotencyKey->value;
        $this->memo = $memo;
        $this->referenceType = $referenceType;
        $this->referenceId = $referenceId;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getParticipant(): ?Participant
    {
        return $this->participant;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getKind(): LedgerKind
    {
        return $this->kind;
    }

    public function getReferenceType(): ?ReferenceType
    {
        return $this->referenceType;
    }

    public function getReferenceId(): ?Uuid
    {
        return $this->referenceId;
    }

    public function getIdempotencyKey(): IdempotencyKey
    {
        return IdempotencyKey::fromString($this->idempotencyKey);
    }

    public function getMemo(): string
    {
        return $this->memo;
    }

    public function getCreatedBy(): ?Uuid
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
