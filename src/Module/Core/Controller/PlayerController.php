<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Betting\Contract\MarketSnapshot;
use App\Module\Core\Domain\Countdown;
use App\Module\Core\Domain\PlayerFocus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Security\ThemeCookie;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\PlayerDuel;
use App\Module\Duels\Contract\PlayerDuelReaderInterface;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Teams\Contract\DraftReaderInterface;
use App\Module\Teams\Contract\PlayerTeamMatch;
use App\Module\Teams\Contract\PlayerTeamMatchReaderInterface;
use App\Shared\Realtime\Subscription;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'écran joueur : le téléphone de la partie (artboards « Joueur · Lobby » et
 * « Joueur · Ton duel … »). Ma cagnotte d'abord, mon duel dès qu'il y en a un,
 * le programme, puis qui est déjà là — la liste se remplit toute seule par le
 * canal `lobby`, et le duel par le canal privé du joueur.
 */
final class PlayerController extends AbstractController
{
    /** Ce téléphone a déjà vu l'info-bulle « Première fois ici ? » (#212). */
    private const string ESSENTIALS_SEEN = 'bc_essentials_seen';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly Subscription $subscription,
        private readonly BalanceReaderInterface $balances,
        private readonly PlayerDuelReaderInterface $duels,
        private readonly PlayerTeamMatchReaderInterface $teamMatches,
        private readonly MarketLocatorInterface $markets,
        private readonly ClockInterface $clock,
        private readonly RankingReaderInterface $rankings,
        private readonly DraftReaderInterface $draft,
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

        // Le dimanche, le match du moment prend la tête de l'écran : Core ne
        // sait rien des tours d'équipes, il lit un contrat de Teams comme il lit
        // celui de Duels (doc/01-architecture.md §3.4).
        $teamMatch = $this->teamMatches->matchOf($me);
        $duel = $this->duels->duelOf($me);
        $duel = PlayerFocus::keepsDuel($duel, $teamMatch) ? $duel : null;

        // L'info-bulle de la première arrivée (#212) ne se montre qu'une fois
        // par téléphone : la rendre, c'est poser le cookie qui la retient.
        $firstVisit = !$request->cookies->has(self::ESSENTIALS_SEEN);

        $response = $this->render('player/player.html.twig', [
            'firstVisit' => $firstVisit,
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
            // Le rang de chacun, à droite de sa ligne (artboard « Joueur ·
            // Lobby ») : identifiant du participant => sa ligne.
            'standings' => \array_column(
                \array_map(static fn (RankedPlayer $row): array => ['id' => $row->participantId, 'row' => $row], $this->rankings->individual($event)),
                'row',
                'id',
            ),
            // La cagnotte n'est pas une colonne : c'est la somme du livre de
            // comptes (doc/02-base-de-donnees.md §1).
            'wallet' => $this->balances->balance($me),
            // Le duel qui prend la tête de l'écran, s'il y en a un : Core ne
            // sait rien des tours ni des manches, il lit un contrat de Duels
            // (doc/01-architecture.md §3.4). Le match du dimanche le chasse
            // quand il ne montrait que le verdict de la veille.
            'duel' => $duel,
            // Ce que la salle a misé sur son duel, en lecture seule (#184).
            // Duels ne connaît pas les cotes : Core les pose à côté du duel.
            'duelMarket' => $this->duelMarket($event, $duel),
            'teamMatch' => $teamMatch,
            // Le draft des capitaines, quand il est ouvert (#193) : une carte
            // qui y mène, « c'est à toi » pour le capitaine dont c'est le tour.
            'draft' => $this->draft->turn($event),
            // L'adresse du marché du match, pour que le public y aille d'un
            // geste. Un match sans marché ne devient pas un lien mort.
            'teamMarket' => $this->marketOf($event, $teamMatch),
            // Sous le pseudo, ce qu'on est dans la partie (artboard « Joueur ·
            // Lobby »).
            'role' => $this->isGranted(EventVoter::STAFF, $event)
                ? 'Staff'
                : $me->getRole()->label(),
            // Le spectateur qui attend le greffier, ou qui peut lui demander
            // de jouer (#264).
            'wantsToPlay' => $me->wantsToPlay(),
            'mayAskToPlay' => $me->canBeAdmitted() && $event->welcomesPlayers(),
            // Le compte à rebours ne vaut qu'avant le lancement : ensuite,
            // c'est le programme qui dit où on en est.
            'launchIn' => $event->isRunning() ? null : Countdown::label($this->clock->now(), $event->getStartsAt()),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);

        if ($firstVisit) {
            $response->headers->setCookie(
                Cookie::create(self::ESSENTIALS_SEEN, '1')
                    ->withExpires(new \DateTimeImmutable(ThemeCookie::LIFETIME))
                    ->withPath('/')
                    ->withHttpOnly(true)
                    ->withSecure($request->isSecure())
                    ->withSameSite(Cookie::SAMESITE_LAX),
            );
        }

        return $response;
    }

    private function duelMarket(Event $event, ?PlayerDuel $duel): ?MarketSnapshot
    {
        if (null === $duel?->duelId) {
            return null;
        }

        return $this->markets->snapshotsOfDuels($event, [$duel->duelId])[$duel->duelId] ?? null;
    }

    private function marketOf(Event $event, ?PlayerTeamMatch $match): ?string
    {
        if (!$match instanceof PlayerTeamMatch) {
            return null;
        }

        return $this->markets->marketsOfTeamMatches($event, [$match->teamMatchId])[$match->teamMatchId] ?? null;
    }
}
