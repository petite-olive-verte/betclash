<?php

declare(strict_types=1);

namespace App\Module\Core\Realtime;

use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Repository\ParticipantRepository;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Core pousse ce qui arrive dans son lobby, et rien d'autre
 * (doc/07-temps-reel.md §3). Un seul message porte les trois écrans possibles
 * — la grille du maître, la liste du joueur, le compteur des deux : chacun
 * applique ce qui le concerne et ignore les cibles qu'il n'a pas.
 */
#[AsMessageHandler]
final readonly class LobbyPublisher
{
    public function __construct(
        private ParticipantRepository $participants,
        private Publish $publish,
    ) {
    }

    public function __invoke(ParticipantJoined $arrivee): void
    {
        $participant = $this->participants->find($arrivee->participantId);

        if (null === $participant) {
            return;
        }

        $this->publish->stream(
            Topic::lobby($arrivee->eventId),
            'temps-reel/_lobby-arrivee.html.twig',
            [
                'participant' => $participant,
                'total' => \count($this->participants->lobby($participant->getEvent())),
            ],
        );
    }
}
