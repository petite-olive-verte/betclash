<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Service\WriteSlogan;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le slogan de mon équipe, sur mon téléphone (#279) : je le lis, je l'écris
 * ou je le remplace. La dernière version gagne ; les autres membres la
 * trouvent en ouvrant l'onglet.
 */
final class PlayerSloganController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly TeamMemberRepository $members,
        private readonly WriteSlogan $writeSlogan,
        private readonly Subscription $subscription,
    ) {
    }

    #[Route('/e/{code}/slogan', name: 'player_slogan', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->page($request, $event, $me));
    }

    #[Route('/e/{code}/slogan', name: 'player_slogan_write', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function write(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $payload = $request->getPayload();
            $slogan = $payload->getString('slogan');

            if (!$this->isCsrfTokenValid('slogan', $payload->getString('_csrf_token'))) {
                return $this->page($request, $event, $me, 'Le formulaire a expiré. Recommence.', $slogan);
            }

            try {
                $this->writeSlogan->byMember($event, $me, $slogan);
            } catch (InvalidTeam $refusal) {
                return $this->page($request, $event, $me, $refusal->getMessage(), $slogan);
            }

            return $this->redirectToRoute('player_slogan', ['code' => $event->getJoinCode()->value]);
        });
    }

    /** La page ; un refus la re-rend en 422 avec la saisie du joueur. */
    private function page(Request $request, Event $event, Participant $me, ?string $error = null, ?string $typed = null): Response
    {
        $team = $this->members->of($event, $me)?->getTeam();

        return $this->render('player/slogan.html.twig', [
            'event' => $event,
            'team' => $team,
            'typed' => $typed,
            'error' => $error,
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @param callable(Event, Participant): Response $then
     */
    private function onEvent(string $code, callable $then): Response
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

        return $then($event, $me);
    }
}
