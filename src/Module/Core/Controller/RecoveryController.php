<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\SessionCookie;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\RecoveryLink;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Reprendre sa place depuis un lien du commissaire (MVP-19).
 *
 * Deux temps, à dessein. Le `GET` ne fait que **montrer** de qui on s'apprête
 * à prendre la place ; seul le `POST` pose le cookie. C'est le garde-fou du
 * commissaire qui scanne son propre QR : le drapeau staff vit sur la session,
 * et confirmer sur son téléphone lui coûterait le desk.
 *
 * Un lien mal signé, expiré ou déjà consommé rend la même réponse — 410, « ce
 * lien n'est plus valable » — sans dire lequel des trois : à quoi bon
 * renseigner celui qui essaie.
 */
final class RecoveryController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly RecoveryLink $links,
        private readonly UriSigner $signer,
    ) {
    }

    #[Route('/e/{code}/recovery', name: 'recovery', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (!$event instanceof Event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->signer->checkRequest($request)) {
            return $this->expired();
        }

        $participant = $this->participantOf($event, $request->query->getString('participant'));
        $nonce = $request->query->getString('nonce');

        if (!$participant instanceof Participant || !$participant->awaitsRecovery($nonce)) {
            return $this->expired();
        }

        if (!$request->isMethod('POST')) {
            return $this->render('player/recovery.html.twig', [
                'event' => $event,
                'participant' => $participant,
            ]);
        }

        if (!$this->isCsrfTokenValid('recovery', $request->getPayload()->getString('_csrf_token'))) {
            return $this->expired();
        }

        $token = $this->links->claim($participant, $nonce, $request->headers->get('User-Agent'));

        if (null === $token) {
            return $this->expired();
        }

        $response = $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
        $response->headers->setCookie(SessionCookie::create($token, $request->isSecure()));

        return $response;
    }

    private function participantOf(Event $event, string $id): ?Participant
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $participant = $this->participants->find(Uuid::fromString($id));

        return $participant instanceof Participant && $participant->getEvent()->getId()->equals($event->getId())
            ? $participant
            : null;
    }

    private function expired(): Response
    {
        return $this->render('player/recovery-expired.html.twig', [], new Response(status: Response::HTTP_GONE));
    }
}
