<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Exception\InvalidPlayRequest;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\PlayRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Je veux jouer » : un spectateur demande au greffier d'entrer dans
 * l'appariement (#264). Le retardataire qui a choisi « Je joue » à l'entrée
 * n'en a pas besoin, sa demande part avec lui ; ce bouton sert à qui a d'abord
 * choisi de regarder.
 *
 * POST-redirection-GET, comme le reste du téléphone. Un refus revient en
 * message sur l'écran du joueur, par le même emplacement que « Je suis là ».
 */
final class PlayRequestController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly PlayRequest $playRequest,
    ) {
    }

    #[Route('/e/{code}/jouer', name: 'player_play_request', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $back = $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);

        if (!$this->isCsrfTokenValid('play-request', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('ready', 'Le formulaire a expiré. Recommence.');

            return $back;
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        try {
            $this->playRequest->ask($me);
        } catch (InvalidPlayRequest $refusal) {
            $this->addFlash('ready', $refusal->getMessage());
        }

        return $back;
    }
}
