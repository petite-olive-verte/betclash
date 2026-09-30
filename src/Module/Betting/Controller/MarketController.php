<?php

declare(strict_types=1);

namespace App\Module\Betting\Controller;

use App\Module\Betting\Domain\Board;
use App\Module\Betting\Domain\CampCommitment;
use App\Module\Betting\Domain\Exception\BetRefused;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Bet;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\MarketBoard;
use App\Module\Betting\Service\MarketRoster;
use App\Module\Betting\Service\MarketSnapshots;
use App\Module\Betting\Service\PlaceBet;
use App\Module\Betting\Service\Wallet;
use App\Module\Betting\Service\WithdrawBet;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\GridDuel;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le marché d'un duel, vu du téléphone (MVP-11, artboards « Joueur · Marché
 * ouvert », « ...fermé », « ...réglé », « ...mon duel »).
 *
 * Trois gestes seulement : regarder les cotes, poser une mise, la reprendre.
 * Le MVP ayant coupé les Live Components (doc/13-tickets.md §1), la mise passe
 * par un formulaire classique en POST-redirection-GET ; ce sont les **cotes**
 * qui arrivent toutes seules, poussées sur `market/{id}`.
 *
 * Ce qui dépend du lecteur — son solde, son plafond, ses mises — n'est rendu
 * qu'ici, à son écran, jamais poussé sur un canal public.
 */
final class MarketController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** Le montant sur lequel le ticket s'ouvre (artboard « Ticket déplié »). */
    private const int DEFAULT_STAKE = 10;

    public function __construct(
        private readonly EventFinder $events,
        private readonly MarketRepository $markets,
        private readonly BetRepository $bets,
        private readonly ParticipantRepository $participants,
        private readonly MarketBoard $board,
        private readonly MarketRoster $roster,
        private readonly PlaceBet $placeBet,
        private readonly WithdrawBet $withdrawBet,
        private readonly Wallet $wallet,
        private readonly Subscription $subscription,
        private readonly MarketSnapshots $snapshots,
        private readonly RoundGridReaderInterface $grid,
    ) {
    }

    #[Route('/e/{code}/market/{id}', name: 'market', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Uuid $id, Request $request): Response
    {
        return $this->onMarket($code, $id, fn (Event $event, Market $market, Participant $me): Response => $this->page($request, $event, $market, $me));
    }

    #[Route('/e/{code}/market/{id}/bet', name: 'market_bet', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function bet(string $code, Uuid $id, Request $request): Response
    {
        return $this->onMarket($code, $id, function (Event $event, Market $market, Participant $me) use ($request): Response {
            $payload = $request->getPayload();
            $amount = $payload->getInt('amount');
            $outcomeId = $payload->getString('outcome');

            if (!$this->isCsrfTokenValid('market', $payload->getString('_csrf_token'))) {
                return $this->page($request, $event, $market, $me, 'Le formulaire a expiré. Recommence.', $amount, $outcomeId);
            }

            $outcome = $this->outcomeOf($market, $outcomeId);

            if (!$outcome instanceof Outcome) {
                return $this->page($request, $event, $market, $me, 'Choisis un camp.', $amount, $outcomeId);
            }

            try {
                ($this->placeBet)($me, $outcome, $amount);
            } catch (BetRefused $refusal) {
                // Un refus est une règle du jeu, pas un incident : son message
                // est écrit pour être montré tel quel (artboard « Ticket erreur »).
                return $this->page($request, $event, $market, $me, $refusal->getMessage(), $amount, $outcomeId);
            }

            return $this->backToMarket($event, $market);
        });
    }

    #[Route('/e/{code}/market/{id}/withdraw', name: 'market_withdraw', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function withdraw(string $code, Uuid $id, Request $request): Response
    {
        return $this->onMarket($code, $id, function (Event $event, Market $market, Participant $me) use ($request): Response {
            $payload = $request->getPayload();

            if (!$this->isCsrfTokenValid('market', $payload->getString('_csrf_token'))) {
                return $this->page($request, $event, $market, $me, 'Le formulaire a expiré. Recommence.');
            }

            $reference = $payload->getString('bet');
            $bet = Uuid::isValid($reference) ? $this->bets->find(Uuid::fromString($reference)) : null;

            // Une mise d'un autre marché n'a rien à faire ici, et une mise qui
            // n'existe pas non plus : dans les deux cas on ne dit rien de plus
            // que « ce n'est pas ta mise » — le service tranchera le reste.
            if (!$bet instanceof Bet || !$bet->getMarket()->getId()->equals($market->getId())) {
                return $this->page($request, $event, $market, $me, 'Ce n\'est pas ta mise.');
            }

            try {
                ($this->withdrawBet)($bet, $me);
            } catch (BetRefused $refusal) {
                return $this->page($request, $event, $market, $me, $refusal->getMessage());
            }

            return $this->backToMarket($event, $market);
        });
    }

    /**
     * La page, dans tous ses états. Un refus la re-rend avec son message et la
     * saisie du joueur, en 422 : il ne perd ni son montant ni son camp.
     */
    private function page(
        Request $request,
        Event $event,
        Market $market,
        Participant $me,
        ?string $error = null,
        ?int $amount = null,
        ?string $selected = null,
    ): Response {
        $board = $this->board->of($market);
        $allowance = $this->placeBet->allowance($market, $me);
        $mine = $this->roster->involves($market, $me);
        $commitment = $this->placeBet->commitment($market, $me);
        $checked = $this->checkedCamp($board, $commitment, $selected);
        $stake = $amount ?? self::DEFAULT_STAKE;

        return $this->render('market/market.html.twig', [
            'event' => $event,
            'market' => $market,
            'board' => $board,
            'title' => \implode(' — ', \array_map(static fn ($row): string => $row->label, $board->rows)),
            'wallet' => $this->wallet->balance($me),
            'allowance' => $allowance,
            // Un joueur du duel — ou un membre d'une des deux équipes en lice —
            // ne mise ni pour ni contre lui-même : les tuiles se grisent avant
            // qu'il n'essaie (doc/06-paris-et-cotes.md §5).
            'mine' => $mine,
            // Le camp déjà tenu, s'il y en a un : les autres se verrouillent
            // avant que le parieur n'essaie (MVP-10b).
            'commitment' => $commitment,
            'checked' => $checked,
            // Le ticket s'ouvre sur ce montant, et son gain potentiel est
            // calculé **en comptant la mise** — le calcul même que le ticket
            // refait en direct à chaque chiffre tapé (#162).
            'stake' => $stake,
            'potential' => null !== $checked && $stake > 0 ? $board->potentialPayout($checked, $stake) : null,
            // Qui a misé, combien de parieurs payés et combien de jetons
            // distribués : le fil « Sur ce duel » et le résumé du marché réglé.
            'snapshot' => $this->snapshots->of($market),
            // Le jeu, le tour et le score, sous le titre (artboard « Joueur ·
            // Marché ouvert ») — pour un duel seulement : la grille du
            // dimanche n'a pas de lecteur équivalent.
            'headline' => $this->headline($event, $market),
            // La phrase du camp tenu, sauf quand le refus affiché la dit déjà :
            // la même deux fois et le parieur croirait avoir mal lu. Un refus
            // d'une autre nature — le plafond, la poche vide — ne l'efface pas,
            // c'est elle qui explique le camp verrouillé.
            'campNotice' => $commitment->isEmpty() || $error === $commitment->advice() ? null : $commitment->advice(),
            // Le sujet, pour que la page nomme ce qu'elle montre : « ton
            // propre duel » sur un match du dimanche parlerait d'autre chose.
            'teamMatch' => SubjectType::TeamMatch === $market->getSubjectType(),
            'bets' => $this->bets->of($market, $me),
            'error' => $error,
            'amount' => $amount,
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $me->getId()),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Le duel du marché tel que la grille du tour le lit : son jeu, son tour,
     * son score. Rien pour un match d'équipe.
     *
     * @return array{round: GridRound, duel: GridDuel}|null
     */
    private function headline(Event $event, Market $market): ?array
    {
        if (SubjectType::Duel !== $market->getSubjectType()) {
            return null;
        }

        $duelId = $market->getSubjectId()->toRfc4122();

        foreach ($this->grid->grid($event) as $round) {
            foreach ($round->duels as $duel) {
                if ($duel->duelId === $duelId) {
                    return ['round' => $round, 'duel' => $duel];
                }
            }
        }

        return null;
    }

    /**
     * Le camp que le bulletin présente coché : la saisie rejouée si elle est
     * encore jouable, sinon le camp déjà tenu, sinon le premier du tableau.
     *
     * Ce détour n'est pas décoratif. Un bouton radio désactivé n'est pas envoyé
     * par le navigateur : cocher le camp verrouillé — celui que le parieur vient
     * de tenter — ferait une soumission sans camp du tout, et il s'entendrait
     * répondre « choisis un camp » alors qu'il venait d'en choisir un (MVP-10b).
     */
    private function checkedCamp(Board $board, CampCommitment $commitment, ?string $selected): ?string
    {
        // Le camp rejoué doit d'abord être un camp de **ce** tableau : la règle
        // du camp tenu ne juge pas ce qu'elle ne connaît pas, et un `outcome`
        // inconnu laisserait le bulletin sans aucun camp coché.
        if (null !== $selected && $board->has($selected) && $commitment->allows($selected)) {
            return $selected;
        }

        return $commitment->soleCamp() ?? $board->firstCamp();
    }

    /**
     * Le tronc commun des trois routes : la partie existe, ce téléphone en
     * est, et le marché est bien le sien.
     *
     * @param callable(Event, Market, Participant): Response $then
     */
    private function onMarket(string $code, Uuid $id, callable $then): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $market = $this->markets->find($id);

        // Un marché d'une autre partie est introuvable, pas interdit : le code
        // de partie ne doit rien apprendre sur les autres évènements.
        if (!$market instanceof Market || !$market->getEvent()->getId()->equals($event->getId())) {
            return $this->render('market/unknown.html.twig', ['event' => $event], new Response(status: Response::HTTP_NOT_FOUND));
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        return $then($event, $market, $me);
    }

    private function outcomeOf(Market $market, string $outcomeId): ?Outcome
    {
        foreach ($market->getOutcomes() as $outcome) {
            if ($outcome->getId()->toRfc4122() === $outcomeId) {
                return $outcome;
            }
        }

        return null;
    }

    private function backToMarket(Event $event, Market $market): Response
    {
        return $this->redirectToRoute('market', [
            'code' => $event->getJoinCode()->value,
            'id' => $market->getId()->toRfc4122(),
        ]);
    }
}
