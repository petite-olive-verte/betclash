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
        private readonly BalanceReaderInterface $balances,
    ) {
    }

    #[Route('/e/{code}', name: 'player', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        $lobby = $this->participants->lobby($event);

        return $this->render('player/player.html.twig', [
            'event' => $event,
            'identity' => $identity,
            'staff' => $this->isGranted(EventVoter::STAFF, $event),
            // Le compteur porte la salle entière ; la liste, tout le monde
            // sauf soi — on se lit déjà en haut de l'écran.
            'total' => \count($lobby),
            'others' => \array_values(\array_filter(
                $lobby,
                static fn (Participant $participant): bool => !$participant->getId()->equals($identity->participantId),
            )),
            // La cagnotte n'est pas une colonne : c'est la somme du livre de
            // comptes (doc/02-base-de-donnees.md §1).
            'wallet' => $this->balances->balance($me),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);
    }
}
