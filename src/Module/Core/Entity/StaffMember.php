<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\StaffRole;
use App\Module\Core\Repository\StaffMemberRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Un membre de l'équipe d'organisation d'une partie (#174), invité par
 * e-mail avant même d'avoir rejoint : c'est l'écart à doc/02 §3, qui
 * rattachait le staff à un participant (ADR-042).
 *
 * L'invitation attend jusqu'à ce que l'invité suive son lien de connexion ;
 * elle porte alors son compte. Retirée, elle ne donne plus rien, et une
 * nouvelle invitation à la même adresse repart de zéro.
 */
#[ORM\Entity(repositoryClass: StaffMemberRepository::class)]
#[ORM\Table(name: 'core_event_staff')]
#[ORM\Index(name: 'idx_core_event_staff_event', columns: ['event_id'])]
#[ORM\Index(name: 'idx_core_event_staff_email', columns: ['email'])]
#[ORM\Index(name: 'idx_core_event_staff_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_core_event_staff_invited_by', columns: ['invited_by_id'])]
#[ORM\UniqueConstraint(name: 'uniq_core_event_staff_active', columns: ['event_id', 'email'], options: ['where' => '(revoked_at IS NULL)'])]
class StaffMember
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(length: EmailAddress::MAX_LENGTH)]
    private string $email;

    #[ORM\Column(length: 16, enumType: StaffRole::class)]
    private StaffRole $role;

    /** Le compte de l'invité, une fois l'invitation acceptée. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'invited_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $invitedBy;

    #[ORM\Column(name: 'invited_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $invitedAt;

    #[ORM\Column(name: 'accepted_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acceptedAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(Event $event, EmailAddress $email, StaffRole $role, ?User $invitedBy, \DateTimeImmutable $at)
    {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->email = $email->value;
        $this->role = $role;
        $this->invitedBy = $invitedBy;
        $this->invitedAt = $at;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getEmail(): EmailAddress
    {
        return EmailAddress::fromString($this->email);
    }

    public function getRole(): StaffRole
    {
        return $this->role;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getInvitedBy(): ?User
    {
        return $this->invitedBy;
    }

    public function isAccepted(): bool
    {
        return null !== $this->acceptedAt;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    /** L'invité a suivi son lien : l'invitation porte désormais son compte. */
    public function accept(User $user, \DateTimeImmutable $at): void
    {
        if ($this->isRevoked() || $this->isAccepted()) {
            return;
        }

        $this->user = $user;
        $this->acceptedAt = $at;
    }

    public function revoke(\DateTimeImmutable $at): void
    {
        $this->revokedAt ??= $at;
    }

    public function assign(StaffRole $role): void
    {
        $this->role = $role;
    }

    /** Ce compte-là tient-il ce rôle, invitation acceptée et pas retirée ? */
    public function isHeldBy(User $user): bool
    {
        return !$this->isRevoked() && ($this->user?->getId()->equals($user->getId()) ?? false);
    }
}
