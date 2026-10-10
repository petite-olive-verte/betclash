<?php

declare(strict_types=1);

namespace App\Module\Core\Realtime;

use App\Module\Core\Event\PlayRequestAnswered;
use App\Module\Core\Repository\ParticipantRepository;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * La réponse du greffier arrive sur le téléphone du demandeur, par son canal
 * privé (#264) : la carte de la demande change. Le rôle sous le pseudo, lui,
 * suit au prochain chargement — sur le téléphone du staff, il dit « Staff »,
 * et le fragment ne peut pas le savoir.
 *
 * Le fragment ne porte aucun formulaire : il se rend dans la requête du desk,
 * dont le jeton CSRF ne vaudrait rien sur le téléphone. Après un refus, le
 * bouton « Je veux jouer » revient au chargement suivant.
 */
#[AsMessageHandler]
final readonly class PlayRequestPublisher
{
    public function __construct(
        private ParticipantRepository $participants,
        private Publish $publish,
    ) {
    }

    public function __invoke(PlayRequestAnswered $answer): void
    {
        $participant = $this->participants->find($answer->participantId);

        if (null === $participant) {
            return;
        }

        $this->publish->stream(
            Topic::participant($answer->eventId, $answer->participantId),
            'realtime/_play-request.html.twig',
            [
                'participant' => $participant,
                'admitted' => $answer->admitted,
            ],
        );
    }
}
