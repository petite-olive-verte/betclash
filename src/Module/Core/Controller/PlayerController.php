<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'écran joueur : le lobby du téléphone (artboard « Joueur · Lobby »). Ma
 * cagnotte d'abord, le programme, puis qui est déjà là — la liste se remplit
 * toute seule par le canal `lobby`.
 */
final class PlayerController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly Subscription $subscription,
        private readonly BalanceReaderInterface $soldes,
    ) {
    }

    #[Route('/e/{code}', name: 'partie', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code, Request $request): Response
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

        $moi = $this->participants->find($identite->participantId);
        \assert($moi instanceof Participant);

        $lobby = $this->participants->lobby($event);

        return $this->render('joueur/partie.html.twig', [
            'event' => $event,
            'identite' => $identite,
            'staff' => $this->isGranted(EventVoter::STAFF, $event),
            // Le compteur porte la salle entière ; la liste, tout le monde
            // sauf soi — on se lit déjà en haut de l'écran.
            'total' => \count($lobby),
            'autres' => \array_values(\array_filter(
                $lobby,
                static fn (Participant $participant): bool => !$participant->getId()->equals($identite->participantId),
            )),
            // La cagnotte n'est pas une colonne : c'est la somme du livre de
            // comptes (doc/02-base-de-donnees.md §1).
            'cagnotte' => $this->soldes->balance($moi),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identite->participantId),
        ]);
    }
}
