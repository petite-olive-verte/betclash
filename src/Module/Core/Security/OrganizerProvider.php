<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Les comptes d'organisateur, retrouvés par leur adresse (#169).
 *
 * Une adresse sans compte rend un compte **neuf, non enregistré** : le lien
 * magique se signe et se vérifie sur lui, et `OnOrganizerLogin` ne l'écrit en
 * base qu'une fois le lien suivi. Personne d'autre que l'application ne sait
 * signer un lien, donc personne ne crée de compte sans avoir reçu l'e-mail.
 *
 * @implements UserProviderInterface<User>
 */
final readonly class OrganizerProvider implements UserProviderInterface
{
    public function __construct(private UserRepository $users)
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        try {
            $email = EmailAddress::fromString($identifier);
        } catch (InvalidEmailAddress) {
            throw new UserNotFoundException(\sprintf('« %s » n\'est pas une adresse.', $identifier));
        }

        return $this->users->findOneByEmail($email) ?? new User($email);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('« %s » n\'est pas un compte.', $user::class));
        }

        return $this->users->find($user->getId())
            ?? throw new UserNotFoundException(\sprintf('Le compte « %s » n\'existe plus.', $user->getUserIdentifier()));
    }

    public function supportsClass(string $class): bool
    {
        return User::class === $class || \is_subclass_of($class, User::class);
    }
}
