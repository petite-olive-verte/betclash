<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Repository\ParticipantRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le pare-feu recharge une identité depuis l'identifiant du participant. Le
 * drapeau staff, lui, appartient à la session : un rechargement le perd, donc
 * l'authentifieur reste la voie normale.
 *
 * @implements UserProviderInterface<ParticipantIdentity>
 */
final readonly class ParticipantProvider implements UserProviderInterface
{
    public function __construct(private ParticipantRepository $participants)
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $participant = Uuid::isValid($identifier)
            ? $this->participants->find(Uuid::fromString($identifier))
            : null;

        if (null === $participant || ParticipantStatus::Kicked === $participant->getStatus()) {
            throw new UserNotFoundException(\sprintf('Aucun participant actif « %s ».', $identifier));
        }

        return new ParticipantIdentity(
            $participant->getId(),
            $participant->getEvent()->getId(),
            $participant->getNickname(),
            $participant->getAvatar(),
            false,
        );
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof ParticipantIdentity) {
            throw new UnsupportedUserException(\sprintf('« %s » n\'est pas une identité de participant.', $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return ParticipantIdentity::class === $class;
    }
}
