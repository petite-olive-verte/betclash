<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Entity\Session;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * L'identité légère que porte une session anonyme : de qui il s'agit, dans
 * quel évènement, et si ce téléphone est celui du staff. Aucun mot de passe,
 * rien à effacer.
 */
final readonly class ParticipantIdentity implements UserInterface
{
    public function __construct(
        public Uuid $participantId,
        public Uuid $eventId,
        public string $nickname,
        public string $avatar,
        public bool $staff,
    ) {
    }

    public static function fromSession(Session $session): self
    {
        $participant = $session->getParticipant();

        return new self(
            $participant->getId(),
            $participant->getEvent()->getId(),
            $participant->getNickname(),
            $participant->getAvatar(),
            $session->isStaff(),
        );
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->staff ? ['ROLE_PARTICIPANT', 'ROLE_STAFF'] : ['ROLE_PARTICIPANT'];
    }

    public function getUserIdentifier(): string
    {
        return $this->participantId->toRfc4122();
    }

    public function eraseCredentials(): void
    {
    }
}
