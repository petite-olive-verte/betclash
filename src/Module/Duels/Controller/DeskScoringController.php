<?php

declare(strict_types=1);

namespace App\Module\Duels\Controller;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Domain\DuelSide;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Domain\Verdict;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Duels\Service\UndoLastLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Le desk du greffier : la liste des duels dans leur ordre de passage, et
 * l'écran à deux gros boutons (MVP-14, artboards « Desk · Liste greffier »,
 * « Desk · Saisie duel », « Desk · Confirmation », « Desk · Conflit »).
 *
 * L'ordre est celui du tour puis de la file : un tour se joue à un jeu et ses
 * duels s'y enchaînent (#99), donc suivre la liste, c'est suivre la salle.
 *
 * Trois gestes seulement, parce qu'un greffier debout à côté d'une table n'en
 * fait pas d'autres : une manche pour l'un, une manche pour l'autre, et la
 * dernière manche qu'on reprend quand on s'est trompé de bouton.
 *
 * La manche décisive passe par un écran de confirmation. Elle ne coûte pas le
 * même prix que les autres — elle fige les points, verse les jetons et règle
 * le marché de toute la salle — et un pouce qui glisse ne doit pas déclencher
 * ça sans qu'on l'ait lu.
 *
 * Deux greffiers sur le même duel, c'est le cas normal d'une soirée : le
 * formulaire emporte la version du duel qu'il a affichée, et une version
 * périmée mène à l'écran de conflit plutôt qu'à une manche de trop.
 */
final class DeskScoringController extends DeskController
{
    private const string UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        EventFinder $events,
        private readonly DuelRepository $duels,
        private readonly ParticipantRepository $participants,
        private readonly CatalogueReaderInterface $catalogue,
        private readonly RecordLeg $recordLeg,
        private readonly UndoLastLeg $undoLastLeg,
        private readonly ProjectScreen $screen,
        private readonly Subscription $subscription,
    ) {
        parent::__construct($events);
    }

    #[Route('/e/{code}/desk/scoring', name: 'desk_scoring', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function scoring(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            $duels = $this->duels->inPlayingOrder($event);
            $tab = $request->query->getString('tab', 'todo');

            return $this->render('desk/scoring.html.twig', [
                'event' => $event,
                'tab' => \in_array($tab, ['todo', 'running', 'done'], true) ? $tab : 'todo',
                'duels' => $duels,
                'counts' => $this->counts($duels),
                'games' => $this->gameNames($event),
                // Les canaux publics : la présence des joueurs arrive sur
                // celui de chaque duel (#185).
                'topics' => $this->subscription->forMaster($request, $event->getId()),
            ]);
        });
    }

    #[Route('/e/{code}/desk/scoring/{duelId}', name: 'desk_scoring_duel', requirements: ['code' => self::CODE, 'duelId' => self::UUID], methods: ['GET'])]
    public function duel(string $code, string $duelId): Response
    {
        return $this->onDesk($code, function (Event $event) use ($duelId): Response {
            $duel = $this->duelOf($event, $duelId);

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
            }

            return $this->sheet($duel);
        });
    }

    #[Route('/e/{code}/desk/scoring/{duelId}/confirm/{winnerId}', name: 'desk_scoring_confirm', requirements: ['code' => self::CODE, 'duelId' => self::UUID, 'winnerId' => self::UUID], methods: ['GET'])]
    public function confirm(string $code, string $duelId, string $winnerId): Response
    {
        return $this->onDesk($code, function (Event $event) use ($duelId, $winnerId): Response {
            $duel = $this->duelOf($event, $duelId);

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
            }

            $winner = $this->campOf($duel, $winnerId);

            // Plus décisive du tout : le duel a bougé entre-temps, ou ce joueur
            // n'en est pas. On renvoie à la saisie plutôt que d'annoncer un
            // verdict qui ne se produirait pas.
            if (!$winner instanceof Participant || !$duel->wouldDecide($winner)) {
                return $this->redirectToRoute('desk_scoring_duel', [
                    'code' => $event->getJoinCode()->value,
                    'duelId' => $duel->getId()->toRfc4122(),
                ]);
            }

            $aWins = $winner->getId()->equals($duel->getParticipantA()->getId());

            $verdict = Verdict::of(
                $duel->getScoreA() + ($aWins ? 1 : 0),
                $duel->getScoreB() + ($aWins ? 0 : 1),
                $event->getRules()->duels,
            );

            // L'écran annonce ce que la saisie va **écrire**, et non ce que le
            // barème dit : sur un duel joker, le camp qui le tient ne marque
            // rien et ne touche rien (#135). Promettre le contraire ferait
            // confirmer au greffier un verdict que le duel ne rendra pas.
            return $this->render('desk/confirm.html.twig', [
                'event' => $event,
                'duel' => $duel,
                'winner' => $winner,
                'verdict' => $verdict,
                'pointsA' => $duel->pointsAwardedTo(DuelSide::A, $verdict->pointsA),
                'pointsB' => $duel->pointsAwardedTo(DuelSide::B, $verdict->pointsB),
                'reward' => $duel->holdsJoker($winner) ? 0 : $event->getRules()->betting->rewards->duelWon,
                'game' => $this->gameNames($event)[$duel->getGameId()?->toRfc4122()] ?? null,
            ]);
        });
    }

    #[Route('/e/{code}/desk/scoring/{duelId}/leg', name: 'desk_scoring_leg', requirements: ['code' => self::CODE, 'duelId' => self::UUID], methods: ['POST'])]
    public function leg(string $code, string $duelId, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($duelId, $request): Response {
            $duel = $this->duelOf($event, $duelId);

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($duel, 'Le formulaire a expiré. Recommence.');
            }

            $winner = $this->campOf($duel, $request->getPayload()->getString('winner'));

            if (!$winner instanceof Participant) {
                return $this->sheet($duel, 'Ce joueur ne joue pas ce duel.');
            }

            if ($request->getPayload()->getInt('version') !== $duel->getVersion()) {
                return $this->render('desk/conflict.html.twig', [
                    'event' => $event,
                    'duel' => $duel,
                ], new Response(status: Response::HTTP_CONFLICT));
            }

            try {
                ($this->recordLeg)($duel, $winner, $this->greffier());
            } catch (InvalidDuel $refusal) {
                return $this->sheet($duel, $refusal->getMessage());
            }

            return $this->redirectToRoute('desk_scoring_duel', [
                'code' => $event->getJoinCode()->value,
                'duelId' => $duel->getId()->toRfc4122(),
            ]);
        });
    }

    /**
     * « Duel suivant » : le greffier rend le mur à la file.
     *
     * Le verdict qu'il vient de confirmer tient le mur, pour que la salle ait
     * le temps de lire le vainqueur (ADR-030). C'est cet appui qui le relâche,
     * et c'est pour ça que le bouton est un formulaire et non un lien : il
     * écrit.
     *
     * Il ne relâche **que** l'accroche qui désigne ce duel-ci. Une fiche restée
     * ouverte, un second desk, un double appui : tous postent un identifiant
     * qui n'est plus celui tenu, et le geste ne fait alors rien plutôt que de
     * voler le mur à un verdict plus frais. Aucune version à emporter — rien ne
     * s'écrit sur le duel.
     *
     * La vue n'est pas touchée : si le commissaire a posé le classement entre
     * temps, ce geste ne le lui reprend pas.
     */
    #[Route('/e/{code}/desk/scoring/{duelId}/next', name: 'desk_scoring_next', requirements: ['code' => self::CODE, 'duelId' => self::UUID], methods: ['POST'])]
    public function next(string $code, string $duelId, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($duelId, $request): Response {
            $duel = $this->duelOf($event, $duelId);

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($duel, 'Le formulaire a expiré. Recommence.');
            }

            $this->screen->releaseDuel($event, $duel->getId());

            return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
        });
    }

    #[Route('/e/{code}/desk/scoring/{duelId}/undo', name: 'desk_scoring_undo', requirements: ['code' => self::CODE, 'duelId' => self::UUID], methods: ['POST'])]
    public function undo(string $code, string $duelId, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($duelId, $request): Response {
            $duel = $this->duelOf($event, $duelId);

            if (!$duel instanceof Duel) {
                return $this->redirectToRoute('desk_scoring', ['code' => $event->getJoinCode()->value]);
            }

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->sheet($duel, 'Le formulaire a expiré. Recommence.');
            }

            try {
                ($this->undoLastLeg)($duel);
            } catch (InvalidDuel $refusal) {
                return $this->sheet($duel, $refusal->getMessage());
            }

            return $this->redirectToRoute('desk_scoring_duel', [
                'code' => $event->getJoinCode()->value,
                'duelId' => $duel->getId()->toRfc4122(),
            ]);
        });
    }

    /** L'écran de saisie d'un duel. Un refus le re-rend avec son message, en 422. */
    private function sheet(Duel $duel, ?string $error = null): Response
    {
        $event = $duel->getEvent();

        return $this->render('desk/duel.html.twig', [
            'event' => $event,
            'duel' => $duel,
            'game' => $this->gameNames($event)[$duel->getGameId()?->toRfc4122()] ?? null,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Le duel de cette partie, ou rien — un identifiant venu d'ailleurs n'ouvre rien. */
    private function duelOf(Event $event, string $duelId): ?Duel
    {
        if (!Uuid::isValid($duelId)) {
            return null;
        }

        $duel = $this->duels->find(Uuid::fromString($duelId));

        return $duel instanceof Duel && $duel->getEvent()->getId()->equals($event->getId()) ? $duel : null;
    }

    /** Le camp désigné par le formulaire, s'il est bien du duel. */
    private function campOf(Duel $duel, string $participantId): ?Participant
    {
        foreach ([$duel->getParticipantA(), $duel->getParticipantB()] as $player) {
            if ($player instanceof Participant && $player->getId()->toRfc4122() === $participantId) {
                return $player;
            }
        }

        return null;
    }

    /**
     * Combien de duels dans chaque onglet : le greffier voit le reste à faire
     * avant même d'ouvrir la liste.
     *
     * @param list<Duel> $duels
     *
     * @return array{todo: int, running: int, done: int}
     */
    private function counts(array $duels): array
    {
        $counts = ['todo' => 0, 'running' => 0, 'done' => 0];

        foreach ($duels as $duel) {
            ++$counts[match ($duel->getStatus()) {
                DuelStatus::Announced => 'todo',
                DuelStatus::Running => 'running',
                default => 'done',
            }];
        }

        return $counts;
    }

    /**
     * Le nom des jeux, par identifiant : Duels ne connaît du catalogue que ce
     * que Games lui en laisse lire (doc/01-architecture.md §3.4).
     *
     * @return array<string, string>
     */
    private function gameNames(Event $event): array
    {
        $names = [];

        foreach ($this->catalogue->forDuels($event) as $game) {
            $names[$game->id->toRfc4122()] = $game->name;
        }

        return $names;
    }

    /** Qui a appuyé : c'est tout l'audit que garde le MVP (doc/13-tickets.md §1). */
    private function greffier(): ?Participant
    {
        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        return $this->participants->find($identity->participantId);
    }
}
