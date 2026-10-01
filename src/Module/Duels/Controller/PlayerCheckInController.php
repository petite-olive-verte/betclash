<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\CheckIn;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le bouton « Je suis là » de « ton duel » (#185). Un formulaire classique
 * en POST-redirection-GET : la confirmation revient par la page, et par le
 * canal privé du joueur pour ses autres onglets.
 */
final class PlayerCheckInController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly DuelRepository $duels,
        private readonly CheckIn $checkIn,
    ) {
    }

    #[Route('/e/{code}/ready', name: 'player_ready', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        // Pas de jeton CSRF : le bouton vit dans un fragment que Mercure rend
        // aussi depuis la requête du desk, où un jeton de session serait celui
        // du greffier. Le cookie de session est `SameSite=Lax` — un POST venu
        // d'un autre site n'arrive pas authentifié —, et le geste ne fait que
        // dire « je suis là ».
        $back = $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
        $payload = $request->getPayload();

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        $reference = $payload->getString('duel');
        $duel = Uuid::isValid($reference) ? $this->duels->find(Uuid::fromString($reference)) : null;

        // Un duel d'une autre partie n'existe pas ici.
        if (!$duel instanceof Duel || !$duel->getEvent()->getId()->equals($event->getId())) {
            $this->addFlash('ready', 'Ce n\'est pas ton duel.');

            return $back;
        }

        try {
            ($this->checkIn)($duel, $me);
        } catch (InvalidDuel $refusal) {
            $this->addFlash('ready', $refusal->getMessage());
        }

        return $back;
    }
}
