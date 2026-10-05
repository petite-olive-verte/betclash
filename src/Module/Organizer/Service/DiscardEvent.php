<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\Exception\InvalidDiscard;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Supprimer une partie (#253, ADR-051) : elle passe en archive, les
 * téléphones qui y étaient perdent leur session, et le journal dit qui l'a
 * fait. Rien n'est effacé : le livre de comptes est append-only.
 */
final readonly class DiscardEvent
{
    public function __construct(
        private SessionRepository $sessions,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws InvalidDiscard si la partie a été lancée ou n'est plus en circulation
     */
    public function __invoke(Event $event, User $by): void
    {
        $event->discard();

        foreach ($this->sessions->activeIn($event) as $session) {
            $session->revoke();
        }

        $this->entityManager->flush();

        $this->logger->info('Partie supprimée par {by} : « {name} » ({code}).', [
            'by' => $by->getEmail()->value,
            'name' => $event->getName(),
            'code' => $event->getJoinCode()->value,
        ]);
    }
}
