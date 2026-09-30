<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le compte d'un organisateur (#169, doc/02-base-de-donnees.md §3) : une
 * adresse e-mail, et rien d'autre. Pas de mot de passe, on se connecte par
 * lien magique ; le compte naît au premier lien suivi.
 *
 * Un compte n'est pas un participant. Tout ce qui est métier (points, jetons,
 * mises) reste sur le participant ; un organisateur qui joue rejoint sa partie
 * par code, comme tout le monde.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'core_user')]
#[ORM\UniqueConstraint(name: 'uniq_core_user_email', columns: ['email'])]
class User implements UserInterface
{
    public const string ROLE = 'ROLE_ORGANIZER';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: EmailAddress::MAX_LENGTH)]
    private string $email;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * La dernière connexion. Elle entre dans la signature du lien magique :
     * dès qu'un lien a servi, elle bouge, et tous les liens émis avant elle
     * cessent de correspondre. C'est ce qui rend un lien à usage unique.
     */
    #[ORM\Column(name: 'last_login_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    public function __construct(EmailAddress $email)
    {
        $this->id = Uuid::v7();
        $this->email = $email->value;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): EmailAddress
    {
        return EmailAddress::fromString($this->email);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    /** Le lien vient de servir : ceux d'avant ne valent plus rien. */
    public function loggedIn(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email);

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return [self::ROLE];
    }

    /** Un compte ne porte aucun secret : il n'y a rien à effacer. */
    public function eraseCredentials(): void
    {
    }
}
