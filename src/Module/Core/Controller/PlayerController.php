<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Domain\PlayerFocus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\PlayerDuelReaderInterface;
use App\Module\Teams\Contract\PlayerTeamMatch;
use App\Module\Teams\Contract\PlayerTeamMatchReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly Subscription $subscription,
        private readonly BalanceReaderInterface $balances,
        private readonly PlayerDuelReaderInterface $duels,
        private readonly PlayerTeamMatchReaderInterface $teamMatches,
        private readonly MarketLocatorInterface $markets,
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
            // Le duel qui prend la tête de l'écran, s'il y en a un : Core ne
            // sait rien des tours ni des manches, il lit un contrat de Duels
            // (doc/01-architecture.md §3.4). Le match du dimanche le chasse
            // quand il ne montrait que le verdict de la veille.
            'duel' => PlayerFocus::keepsDuel($duel, $teamMatch) ? $duel : null,
            'teamMatch' => $teamMatch,
            // L'adresse du marché du match, pour que le public y aille d'un
            // geste. Un match sans marché ne devient pas un lien mort.
            'teamMarket' => $this->marketOf($event, $teamMatch),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);
    }

    private function marketOf(Event $event, ?PlayerTeamMatch $match): ?string
    {
        if (!$match instanceof PlayerTeamMatch) {
            return null;
        }

        return $this->markets->marketsOfTeamMatches($event, [$match->teamMatchId])[$match->teamMatchId] ?? null;
    }
}
