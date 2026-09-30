<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Session;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\SessionCookie;
use App\Module\Organizer\Service\EventAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le desk s'ouvre à l'équipe d'organisation sans mot de passe (#174,
 * ADR-042).
 *
 * Le desk se tient depuis un téléphone qui a rejoint la partie : c'est sa
 * session de salle qui porte le drapeau staff, comme avec le mot de passe de
 * `.env`. Ce pont vit du côté organisateur, parce que c'est là qu'on sait qui
 * est connecté ; il lit le cookie de la salle, que le navigateur envoie
 * partout.
 *
 * C'est un geste qui engage (ADR-034) : le GET montre ce qu'il fait, seul le
 * POST, avec son jeton, promeut la session. Un lien tiers ou un préchargement
 * ne font donc d'aucun téléphone un desk.
 */
final class DeskBridgeController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventAccess $access,
        private readonly SessionRepository $sessions,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/evenements/{code}/desk', name: 'organizer_desk', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        $event = $this->access->managed($code, $user);
        $session = $this->phoneSession($request, $event);

        if (null === $session) {
            return $this->render('organizer/desk-bridge.html.twig', ['event' => $event, 'joined' => false]);
        }

        if (!$request->isMethod('POST') || !$this->isCsrfTokenValid('organizer_desk', $request->request->getString('_csrf_token'))) {
            return $this->render('organizer/desk-bridge.html.twig', [
                'event' => $event,
                'joined' => true,
                'nickname' => $session->getParticipant()->getNickname(),
            ]);
        }

        $session->promoteToStaff($this->access->membershipOf($event, $user)?->getId());
        $this->entityManager->flush();

        return $this->redirectToRoute('desk', ['code' => $event->getJoinCode()->value]);
    }

    /** La session de salle de ce navigateur, si elle est entrée dans cette partie-ci. */
    private function phoneSession(Request $request, Event $event): ?Session
    {
        $session = $this->sessions->findActiveByTokenHash(
            SessionCookie::hash($request->cookies->getString(SessionCookie::NAME)),
        );

        return null !== $session && $session->getParticipant()->getEvent()->getId()->equals($event->getId()) ? $session : null;
    }
}
