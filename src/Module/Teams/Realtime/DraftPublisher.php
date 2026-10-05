<?php

declare(strict_types=1);

namespace App\Module\Teams\Realtime;

use App\Module\Core\Entity\Event;
use App\Module\Teams\Event\TeamsComposed;
use App\Module\Teams\Service\CaptainDraft;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Le draft des téléphones (#193) : à chaque équipe qui bouge tant que le
 * draft est ouvert, un signal sur le canal `state`, et chaque téléphone ouvert
 * sur le draft recharge son cadre. Le draft fermé, personne n'attend le signal,
 * et le canal que le mur et trente téléphones écoutent ne le porte pas.
 */
final readonly class DraftPublisher
{
    public function __construct(
        private Publish $publish,
        private EntityManagerInterface $entityManager,
        private CaptainDraft $draft,
    ) {
    }

    #[AsMessageHandler]
    public function onTeamsComposed(TeamsComposed $composed): void
    {
        $event = $this->entityManager->find(Event::class, $composed->eventId);

        if (!$event instanceof Event || !$this->draft->isOpen($event)) {
            return;
        }

        $this->publish->stream(Topic::state($composed->eventId), 'realtime/_draft-pulse.html.twig', []);
    }
}
