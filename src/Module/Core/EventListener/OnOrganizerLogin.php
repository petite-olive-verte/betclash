<?php

declare(strict_types=1);

namespace App\Module\Core\EventListener;

use App\Module\Core\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Un lien magique vient de servir (#169) : le compte s'enregistre s'il est
 * neuf, et sa date de connexion bouge, ce qui périme tous les liens émis
 * avant celui-ci.
 */
#[AsEventListener]
final readonly class OnOrganizerLogin
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$user instanceof User) {
            return;
        }

        if (!$this->entityManager->contains($user)) {
            $this->entityManager->persist($user);
        }

        $user->loggedIn($this->clock->now());
        $this->entityManager->flush();
    }
}
