<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'écran joueur. MVP-04 n'en pose que le seuil — « tu es dans la partie » —
 * pour prouver que le cookie authentifie ; le lobby, la cagnotte et les
 * onglets arrivent avec MVP-06.
 */
final class PlayerController extends AbstractController
{
    public function __construct(private readonly EventFinder $events)
    {
    }

    #[Route('/e/{code}', name: 'partie', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('joueur/code-inconnu.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('rejoindre', ['code' => $event->getJoinCode()->value]);
        }

        $identite = $this->getUser();
        \assert($identite instanceof ParticipantIdentity);

        return $this->render('joueur/partie.html.twig', [
            'event' => $event,
            'identite' => $identite,
            'staff' => $this->isGranted(EventVoter::STAFF, $event),
        ]);
    }
}
