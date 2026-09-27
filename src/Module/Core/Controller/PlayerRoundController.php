<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La grille du tour, sur le téléphone (MVP-17).
 *
 * Elle n'a pas d'artboard : les vingt écrans de `design/Écran Joueur.dc.html`
 * n'en contiennent aucun. Le gabarit est transposé de « Maître · Grille du
 * tour » dans le registre « marché » du téléphone — une colonne, dense — sans
 * les cotes ni la barre de répartition, que MVP-18 (#19) apportera.
 *
 * Core compose : les tours viennent d'un contrat de Duels, l'adresse des
 * marchés d'un contrat de Betting, et aucun des deux modules n'apprend
 * l'existence de l'autre (doc/01-architecture.md §3.4).
 */
final class PlayerRoundController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly Subscription $subscription,
        private readonly RoundGridReaderInterface $grid,
        private readonly MarketLocatorInterface $markets,
    ) {
    }

    #[Route('/e/{code}/round', name: 'player_round', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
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

        $rounds = $this->grid->grid($event);

        return $this->render('player/round.html.twig', [
            'event' => $event,
            'identity' => $identity,
            // Qui lit, pour que la carte de son propre duel ne l'invite pas à
            // miser dessus (`GridDuel::involves()`, #95).
            'me' => $identity->participantId->toRfc4122(),
            'rounds' => $rounds,
            // L'adresse du marché de chaque duel, quand il en a un : une ligne
            // sans marché ne devient pas un lien mort (récit 4).
            'markets' => $this->markets->marketsOfDuels($event, $this->duelIdsOf($rounds)),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);
    }

    /**
     * @param list<GridRound> $rounds
     *
     * @return list<string>
     */
    private function duelIdsOf(array $rounds): array
    {
        $ids = [];

        foreach ($rounds as $round) {
            foreach ($round->duels as $duel) {
                $ids[] = $duel->duelId;
            }
        }

        return $ids;
    }
}
