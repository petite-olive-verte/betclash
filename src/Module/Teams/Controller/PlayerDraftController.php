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
use App\Module\Teams\Service\CaptainDraft;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le draft vu du téléphone (#193, artboard « Joueur · Draft capitaine »).
 *
 * Le contenu vit dans un cadre Turbo (`turbo-frame#draft`) rendu pour celui
 * qui regarde : « C'est à toi » ne s'écrit que pour le capitaine dont c'est le
 * tour, et les formulaires portent son jeton. Quand une équipe bouge, le canal
 * `state` ne pousse qu'un signal, et chaque téléphone recharge son cadre — un
 * fragment public ne saurait ni à qui c'est le tour, ni signer un formulaire.
 *
 * Un toucher choisit le joueur ; une confirmation le valide.
 */
final class PlayerDraftController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly CaptainDraft $draft,
        private readonly Subscription $subscription,
    ) {
    }

    #[Route('/e/{code}/draft', name: 'player_draft', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->render('player/draft.html.twig', [
            'event' => $event,
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ] + $this->state($event, $me)));
    }

    /** Le cadre seul, que chaque téléphone recharge quand une équipe bouge. */
    #[Route('/e/{code}/draft/frame', name: 'player_draft_frame', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function frame(string $code): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->render('player/_draft-frame.html.twig', [
            'event' => $event,
        ] + $this->state($event, $me)));
    }

    /** La confirmation, dans le cadre : « Prendre Lina dans l'équipe ? ». */
    #[Route('/e/{code}/draft/confirm/{playerId}', name: 'player_draft_confirm', requirements: ['code' => self::CODE, 'playerId' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function confirm(string $code, string $playerId): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($playerId): Response {
            $player = $this->participants->find(Uuid::fromString($playerId));

            return $this->render('player/_draft-frame.html.twig', [
                'event' => $event,
                'confirming' => $player instanceof Participant && $player->getEvent()->getId()->equals($event->getId()) ? $player : null,
            ] + $this->state($event, $me));
        });
    }

    #[Route('/e/{code}/draft/pick', name: 'player_draft_pick', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function pick(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $payload = $request->getPayload();
            $back = $this->redirectToRoute('player_draft_frame', ['code' => $event->getJoinCode()->value]);

            if (!$this->isCsrfTokenValid('draft', $payload->getString('_csrf_token'))) {
                return $this->refused($event, $me, 'Le formulaire a expiré. Recommence.');
            }

            $reference = $payload->getString('player');
            $player = Uuid::isValid($reference) ? $this->participants->find(Uuid::fromString($reference)) : null;

            if (!$player instanceof Participant || !$player->getEvent()->getId()->equals($event->getId())) {
                return $this->refused($event, $me, 'Ce joueur n\'est pas dans la partie.');
            }

            try {
                $this->draft->pick($event, $me, $player);
            } catch (InvalidTeam $refusal) {
                return $this->refused($event, $me, $refusal->getMessage());
            }

            return $back;
        });
    }

    private function refused(Event $event, Participant $me, string $error): Response
    {
        return $this->render('player/_draft-frame.html.twig', [
            'event' => $event,
            'error' => $error,
        ] + $this->state($event, $me), new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Event $event, Participant $me): array
    {
        $turn = $this->draft->turn($event);

        return [
            'turn' => $turn,
            'mine' => null !== $turn && $turn->isFor($me->getId()->toRfc4122()),
            'free' => $this->draft->free($event),
        ];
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
