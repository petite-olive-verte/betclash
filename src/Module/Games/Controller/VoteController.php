<?php

declare(strict_types=1);

namespace App\Module\Games\Controller;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Domain\Exception\InvalidBallot;
use App\Module\Games\Domain\Exception\VoteRefused;
use App\Module\Games\Service\BallotBox;
use App\Module\Games\Service\BestGameBoard;
use App\Module\Games\Service\CastVote;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'écran de vote du téléphone (MVP-23, artboard « Joueur · Vote »).
 *
 * Trois emplacements — 3, 2, 1 points — remplis depuis le catalogue du
 * scrutin. L'artboard les fait glisser ; le MVP ayant coupé les Live
 * Components (doc/13-tickets.md §1), ce sont trois listes déroulantes et un
 * bouton, en POST-redirection-GET, et le bulletin se refait tant que la phase
 * dure.
 *
 * Mon propre jeu ne m'est pas proposé : l'interdiction se voit avant qu'on
 * l'essaie, et `CastVote` la retient de toute façon (doc/10-securite.md §2).
 */
final class VoteController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** Le scrutin dont ce téléphone a déjà ouvert la page (#179). */
    private const string SEEN = 'bc_vote_seen';

    /** Les trois emplacements du bulletin, du 3 points au 1 point. */
    private const array SLOTS = ['first', 'second', 'third'];

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly BallotBox $ballots,
        private readonly CastVote $castVote,
        private readonly Subscription $subscription,
        private readonly BestGameBoard $bestGame,
    ) {
    }

    #[Route('/e/{code}/vote', name: 'player_vote', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $response = $this->page($request, $event, $me);
            $phase = $this->openBallot($event);

            // L'onglet Vote a été ouvert : il n'est plus neuf pour ce scrutin
            // (#179). Un cookie du téléphone, et non une ligne en base — c'est
            // ce téléphone qui a vu l'onglet, et il n'y a rien à retenir au-delà
            // du week-end.
            if ($phase instanceof Phase) {
                $response->headers->setCookie(Cookie::create(self::SEEN)
                    ->withValue($phase->getId()->toRfc4122())
                    ->withExpires(new \DateTimeImmutable('+3 days'))
                    ->withPath('/')
                    ->withSameSite(Cookie::SAMESITE_LAX)
                    ->withHttpOnly(true));
            }

            return $response;
        });
    }

    #[Route('/e/{code}/vote', name: 'player_vote_cast', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function cast(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $payload = $request->getPayload();
            $chosen = [];

            foreach (self::SLOTS as $slot) {
                $chosen[$slot] = $payload->getString($slot);
            }

            if (!$this->isCsrfTokenValid('vote', $payload->getString('_csrf_token'))) {
                return $this->page($request, $event, $me, 'Le formulaire a expiré. Recommence.', $chosen);
            }

            $phase = $this->openBallot($event);

            if (!$phase instanceof Phase) {
                // Le commissaire a clôturé pendant que je remplissais : le
                // bulletin n'est pas perdu par accident, il est refusé, et on
                // le dit (récit 9).
                return $this->page($request, $event, $me, VoteRefused::noOpenBallot()->getMessage(), $chosen);
            }

            try {
                // Les emplacements gardent leur rang — les clés survivent au
                // filtre : c'est le bulletin qui refuse un trou, pas le
                // contrôleur qui le comble en douce.
                ($this->castVote)($phase, $me, \array_filter(
                    \array_values($chosen),
                    static fn (string $gameId): bool => '' !== $gameId,
                ));
            } catch (InvalidBallot|VoteRefused $refusal) {
                // Un refus est une règle du scrutin, pas un incident : son
                // message est écrit pour être montré tel quel.
                return $this->page($request, $event, $me, $refusal->getMessage(), $chosen);
            }

            return $this->redirectToRoute('player_vote', ['code' => $event->getJoinCode()->value]);
        });
    }

    /**
     * La page, dans tous ses états. Un refus la re-rend avec son message et la
     * saisie du votant, en 422 : il ne perd pas ses trois choix.
     *
     * @param array<string, string> $chosen
     */
    private function page(Request $request, Event $event, Participant $me, ?string $error = null, array $chosen = []): Response
    {
        $phase = $this->openBallot($event);
        $games = $phase instanceof Phase ? $this->ballots->votableGamesFor($phase, $me) : [];

        return $this->render('player/vote.html.twig', [
            'event' => $event,
            'phase' => $phase,
            'games' => $games,
            'own' => $phase instanceof Phase ? $this->ballots->ownGamesIn($phase, $me) : [],
            'slots' => self::SLOTS,
            // Ce que montrent les trois listes : la saisie refusée si elle
            // existe, le bulletin déjà déposé sinon.
            'chosen' => [] !== $chosen ? $chosen : $this->ballot($phase, $me),
            'error' => $error,
            // Sans scrutin ouvert, le dernier dépouillé. La page n'en dit que
            // le nombre de votants : le jeu élu attend son titre (#255).
            'result' => $phase instanceof Phase ? null : $this->bestGame->ballot($event),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Mon bulletin, emplacement par emplacement.
     *
     * @return array<string, string>
     */
    private function ballot(?Phase $phase, Participant $me): array
    {
        $chosen = \array_fill_keys(self::SLOTS, '');

        if (!$phase instanceof Phase) {
            return $chosen;
        }

        foreach ($this->ballots->ballotOf($phase, $me) as $index => $game) {
            $chosen[self::SLOTS[$index]] = $game->getId()->toRfc4122();
        }

        return $chosen;
    }

    /** Le scrutin ouvert, s'il y en a un. */
    private function openBallot(Event $event): ?Phase
    {
        $phase = $event->getActivePhase();

        return $phase instanceof Phase && PhaseKind::Vote === $phase->getKind() ? $phase : null;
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
