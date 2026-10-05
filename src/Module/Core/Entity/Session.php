<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Repository\SessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * La session anonyme : le cookie qui relie un téléphone à un participant, sans
 * compte. Seule l'empreinte du jeton est stockée, jamais le jeton lui-même.
 */
#[ORM\Entity(repositoryClass: SessionRepository::class)]
#[ORM\Table(name: 'core_session')]
#[ORM\UniqueConstraint(name: 'uniq_core_session_token', columns: ['token_hash'])]
class Session
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Participant::class)]
    #[ORM\JoinColumn(name: 'participant_id', nullable: false, onDelete: 'CASCADE')]
    private Participant $participant;

    #[ORM\Column(name: 'token_hash', length: 64)]
    private string $tokenHash;

    #[ORM\Column(name: 'user_agent_hint', length: 120, nullable: true)]
    private ?string $userAgentHint;

    /**
     * Le téléphone qui tient le desk : entré par le mot de passe commissaire
     * de la partie (ADR-049) ou par le pont de l'équipe (ADR-042), c'est sa
     * session qui devient staff.
     */
    #[ORM\Column]
    private bool $staff = false;

    /**
     * L'invitation de l'équipe d'organisation qui a ouvert le desk sur ce
     * téléphone (#174), s'il a été ouvert par le pont et non par le mot de
     * passe. Retirer l'invitation rend la session à la salle.
     */
    #[ORM\Column(name: 'staff_member_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $staffMemberId = null;

    /**
     * Le desk a été ouvert sur ce téléphone par le mot de passe commissaire
     * (#246). Changer le mot de passe de la partie le lui retire : c'est ce
     * qui permet de reprendre la main après une fuite, sans toucher aux
     * téléphones entrés par le pont.
     */
    #[ORM\Column(name: 'staff_by_password', options: ['default' => false])]
    private bool $staffByPassword = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $lastUsedAt;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        Participant $participant,
        string $tokenHash,
        ?string $userAgentHint = null,
    ) {
        $this->id = Uuid::v7();
        $this->participant = $participant;
        $this->tokenHash = $tokenHash;
        $this->userAgentHint = $userAgentHint;
        $this->createdAt = new \DateTimeImmutable();
        $this->lastUsedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    /**
     * Ce téléphone suit son joueur dans la partie relancée (#147).
     *
     * C'est tout ce qu'il faut pour que « personne ne retape rien » :
     * l'identité d'une session se dérive de son participant, donc l'évènement
     * en découle, et ni le cookie ni l'empreinte du jeton ne bougent. Le
     * drapeau staff, qui vit ici, suit du même coup — le desk reste le desk.
     */
    public function moveTo(Participant $participant): void
    {
        $this->participant = $participant;
    }

    public function getParticipant(): Participant
    {
        return $this->participant;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getUserAgentHint(): ?string
    {
        return $this->userAgentHint;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): \DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function isStaff(): bool
    {
        return $this->staff;
    }

    /**
     * Promeut cette session — donc ce téléphone — au rang de staff. Par
     * l'invitation d'un membre de l'équipe, si c'est elle qui ouvre le desk
     * (#174) : son retrait la rétrogradera.
     */
    public function promoteToStaff(?Uuid $staffMemberId = null): void
    {
        $this->staff = true;
        $this->staffMemberId = $staffMemberId;
        $this->staffByPassword = false;
    }

    /** Le téléphone a donné le mot de passe commissaire : il tient le desk jusqu'à ce que ce mot de passe change. */
    public function promoteToStaffByPassword(): void
    {
        $this->staff = true;
        $this->staffMemberId = null;
        $this->staffByPassword = true;
    }

    /** Le téléphone redevient un téléphone de la salle : son invitation est retirée, ou le mot de passe qui lui avait ouvert le desk a changé. */
    public function demote(): void
    {
        $this->staff = false;
        $this->staffMemberId = null;
        $this->staffByPassword = false;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function used(): void
    {
        $this->lastUsedAt = new \DateTimeImmutable();
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }
}
