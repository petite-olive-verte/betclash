<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Teams\Domain\Exception\InvalidSloganVote;
use App\Module\Teams\Domain\SloganBallot;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Service\CastSloganVote;
use App\Module\Teams\Service\SloganVoteBox;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le vote du slogan sur le téléphone (#280) : les slogans des autres équipes,
 * classés 3 · 2 · 1, comme le bulletin du meilleur jeu. Le bulletin se
 * réécrit tant que le vote est ouvert.
 */
final class PlayerSloganVoteController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** Les trois emplacements du bulletin, du 3 points au 1 point. */
    private const array SLOTS = ['first', 'second', 'third'];

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly TeamMemberRepository $members,
        private readonly SloganVoteBox $box,
        private readonly CastSloganVote $cast,
        private readonly Subscription $subscription,
    ) {
    }

    #[Route('/e/{code}/slogan-vote', name: 'player_slogan_vote', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->page($request, $event, $me));
    }

    #[Route('/e/{code}/slogan-vote', name: 'player_slogan_vote_cast', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function cast(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $payload = $request->getPayload();
            $chosen = [];

            foreach (self::SLOTS as $slot) {
                $chosen[$slot] = $payload->getString($slot);
            }

            if (!$this->isCsrfTokenValid('slogan-vote', $payload->getString('_csrf_token'))) {
                return $this->page($request, $event, $me, 'Le formulaire a expiré. Recommence.', $chosen);
            }

            try {
                // Les emplacements gardent leur rang : c'est le bulletin qui
                // refuse un trou, pas le contrôleur qui le comble.
                ($this->cast)($event, $me, \array_filter(\array_values($chosen), static fn (string $teamId): bool => '' !== $teamId));
            } catch (InvalidSloganVote $refusal) {
                return $this->page($request, $event, $me, $refusal->getMessage(), $chosen);
            }

            return $this->redirectToRoute('player_slogan_vote', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * @param array<string, string> $chosen
     */
    private function page(Request $request, Event $event, Participant $me, ?string $error = null, array $chosen = []): Response
    {
        $phase = $this->box->open($event);
        $slogans = $phase instanceof Phase ? $this->box->votableFor($event, $me) : [];

        return $this->render('player/slogan-vote.html.twig', [
            'event' => $event,
            'phase' => $phase,
            // Clos : la phase existe et n'est plus active. L'écran dit alors
            // que le résultat attend la cérémonie, pas que le vote viendra.
            'closed' => !$phase instanceof Phase && $event->slogansAreFrozen(),
            'slogans' => $slogans,
            'own' => $this->members->of($event, $me)?->getTeam(),
            // Un bulletin complet : autant d'emplacements que le domaine en attend.
            'slots' => \array_slice(self::SLOTS, 0, SloganBallot::expectedFor(\count($slogans))),
            'chosen' => [] !== $chosen ? $chosen : $this->ballot($phase, $me),
            'error' => $error,
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return array<string, string>
     */
    private function ballot(?Phase $phase, Participant $me): array
    {
        $chosen = \array_fill_keys(self::SLOTS, '');

        if (!$phase instanceof Phase) {
            return $chosen;
        }

        foreach ($this->box->ballotOf($phase, $me) as $index => $teamId) {
            $chosen[self::SLOTS[$index]] = $teamId;
        }

        return $chosen;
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
