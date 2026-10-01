<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\KeepHistory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * « Garder mon historique » (#194, artboards « Joueur · Moi » et « Joueur ·
 * Paramètres ») : l'adresse se donne depuis les paramètres, le lien reçu par
 * e-mail se confirme, et la partie se rattache au compte.
 *
 * Le lien se confirme d'un `POST`, comme celui de reprise (ADR-014) : un
 * client de messagerie qui précharge les liens ne rattache rien.
 */
final class PlayerHistoryController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly KeepHistory $history,
        private readonly UriSigner $signer,
    ) {
    }

    #[Route('/e/{code}/settings/history', name: 'player_history', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function request(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $back = $this->redirectToRoute('player_settings', ['code' => $event->getJoinCode()->value, '_fragment' => 'settings-history']);

        if (!$this->isCsrfTokenValid('settings', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('history_error', 'Le formulaire a expiré. Recommence.');

            return $back;
        }

        try {
            $email = EmailAddress::fromString($request->getPayload()->getString('email'));
        } catch (InvalidEmailAddress) {
            $this->addFlash('history_error', 'Cette adresse ne ressemble pas à une adresse e-mail.');

            return $back;
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);
        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        if (!$this->history->request($me, $email)) {
            $this->addFlash('history_error', 'Trop de liens pour cette adresse. Attends un quart d\'heure.');

            return $back;
        }

        $this->addFlash('history_sent', $email->value);

        return $back;
    }

    #[Route('/e/{code}/historique', name: 'player_history_confirm', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function confirm(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (!$event instanceof Event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->signer->checkRequest($request)) {
            return $this->render('player/history.html.twig', ['event' => $event, 'state' => 'expired'], new Response(status: Response::HTTP_FORBIDDEN));
        }

        $reference = $request->query->getString('participant');
        $participant = Uuid::isValid($reference) ? $this->participants->find(Uuid::fromString($reference)) : null;

        try {
            $email = EmailAddress::fromString($request->query->getString('email'));
        } catch (InvalidEmailAddress) {
            $email = null;
        }

        if (!$participant instanceof Participant || !$participant->getEvent()->getId()->equals($event->getId()) || null === $email) {
            return $this->render('player/history.html.twig', ['event' => $event, 'state' => 'expired'], new Response(status: Response::HTTP_FORBIDDEN));
        }

        if (!$request->isMethod('POST')) {
            return $this->render('player/history.html.twig', ['event' => $event, 'state' => 'confirm', 'participant' => $participant, 'email' => $email->value]);
        }

        if (!$this->isCsrfTokenValid('history', $request->getPayload()->getString('_csrf_token'))) {
            return $this->render('player/history.html.twig', ['event' => $event, 'state' => 'confirm', 'participant' => $participant, 'email' => $email->value, 'error' => 'Le formulaire a expiré. Recommence.'], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $this->history->confirm($participant, $email);

        return $this->render('player/history.html.twig', ['event' => $event, 'state' => 'done', 'participant' => $participant, 'email' => $email->value]);
    }
}
