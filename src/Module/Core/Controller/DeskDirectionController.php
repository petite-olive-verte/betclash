<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Domain\Exception\InvalidPlayRequest;
use App\Module\Core\Domain\Exception\InvalidRestart;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\PlayRequest;
use App\Module\Core\Service\RecoveryLink;
use App\Module\Core\Service\RestartEvent;
use App\Module\Core\Service\WithdrawParticipant;
use App\Module\Duels\Contract\PendingDuelsReaderInterface;
use App\Module\Teams\Contract\PendingTeamMatchesReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Direction » du desk (MVP-19, artboard « Desk · Direction ») : où
 * en est le programme, et les gestes qui touchent aux personnes.
 *
 * Lancer la partie et passer de phase en phase ; déclarer un forfait ; donner
 * un nouveau lien à qui a perdu sa session ; faire jouer un retardataire, ou
 * refuser sa demande (#264). L'écran dit **avant** ce que le
 * passage de phase fera tomber — les duels qu'on ne jouera plus — parce que
 * c'est irréversible et que le commissaire confirme en connaissance de cause
 * (doc/03-flow-partie.md §2).
 *
 * Il n'y a pas de bouton « clore la partie » : un évènement `finished` sort de
 * `EventFinder::joinable()`, et le desk, le mur et tous les téléphones
 * deviendraient introuvables d'un seul geste.
 *
 * Il y a en revanche « Relancer la partie », qui rejoue tout avec les mêmes
 * joueurs (#147). Comme les trois autres gestes de cette section, il passe par
 * un écran qui dit ce qu'il engage.
 *
 * **Le premier appui est un lien, pas un bouton**, comme la manche décisive du
 * greffier : il mène en `GET` à l'écran qui annonce, et c'est cet écran qui
 * porte le seul formulaire qui écrit. Ce n'est pas un choix de style. Turbo
 * intercepte tout envoi de formulaire et exige une redirection : une réponse
 * `200` rendue depuis un `POST` est **avalée**, l'écran ne change pas, et le
 * commissaire croit que son appui n'a rien fait. Un `POST` natif — Turbo
 * désactivé sur le formulaire — rendrait bien l'écran, mais son rechargement
 * ouvrirait la boîte de dialogue « renvoyer les données », que l'issue exclut
 * explicitement. Le `GET` n'a aucun des deux défauts, et il se recharge.
 *
 * Le second appui, lui, écrit et redirige : il porte un marqueur `engage` qui
 * dit ce qui a été **montré** — le geste attendu pour le programme, la partie
 * affichée pour la relance — de sorte qu'un écran vieilli n'exécute pas autre
 * chose que ce qu'on a lu.
 */
final class DeskDirectionController extends AbstractController
{
    use DeskPage;

    /** Les quatre gestes de la section qui passent par un écran de validation. */
    private const string START = 'start';

    private const string NEXT = 'next';

    private const string FORFEIT = 'forfeit';

    private const string LINK = 'link';

    /** Faire jouer un spectateur, ou refuser sa demande (#264). */
    private const string ADMIT = 'admit';

    private const string DECLINE = 'decline';

    /** Celui-là n'a pas de valeur fixe : son marqueur est la partie affichée. */
    private const string RESTART = 'restart';

    /**
     * Où le lien de reprise attend son unique affichage, entre l'écriture qui
     * le produit et la page qui le montre.
     */
    private const string RECOVERY_SLOT = 'core.desk.recovery';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly PendingDuelsReaderInterface $pending,
        private readonly PendingTeamMatchesReaderInterface $pendingMatches,
        private readonly MarketLocatorInterface $markets,
        private readonly ChangePhase $changePhase,
        private readonly WithdrawParticipant $withdraw,
        private readonly RecoveryLink $links,
        private readonly RestartEvent $restart,
        private readonly PlayRequest $playRequest,
        private readonly TeamReaderInterface $teams,
    ) {
    }

    #[Route('/e/{code}/desk/direction', name: 'desk_direction', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function direction(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            [$recovery, $url] = $this->claimRecovery($event, $request);

            return $this->page($event, recovery: $recovery, url: $url);
        });
    }

    /**
     * L'écran qui dit ce qu'un geste engage, avant de le faire (#147).
     *
     * Il se recalcule à chaque rendu, donc il ne périme pas : un rechargement
     * relit la base, et le geste la relit encore de son côté.
     */
    #[Route('/e/{code}/desk/direction/engage/{gesture}', name: 'desk_direction_engage', requirements: ['code' => self::CODE, 'gesture' => 'start|next|restart|forfeit|link|admit|decline'], methods: ['GET'])]
    public function engage(string $code, string $gesture, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($gesture, $request): Response {
            // Le geste demandé doit être celui que la partie permet. Un lien
            // suivi trop tard — « Lancer la partie » alors qu'elle tourne déjà —
            // ne montre pas un écran qui mentirait : il rend la Direction.
            if (\in_array($gesture, [self::START, self::NEXT], true) && $gesture !== $this->programmeGesture($event)) {
                return $this->back($event);
            }

            $participant = null;

            if (\in_array($gesture, [self::FORFEIT, self::LINK, self::ADMIT, self::DECLINE], true)) {
                $participant = $this->participantOf($event, $request->query->getString('participant'));

                if (!$participant instanceof Participant) {
                    return $this->back($event);
                }

                // Même règle que le lancement : un lien vieilli — un joueur déjà
                // validé, une demande déjà refusée — rend la Direction plutôt
                // qu'un écran qui proposerait ce que le geste refusera.
                if ((self::ADMIT === $gesture && !$participant->canBeAdmitted())
                    || (self::DECLINE === $gesture && !$participant->wantsToPlay())) {
                    return $this->back($event);
                }
            }

            return $this->engagement($event, $gesture, participant: $participant);
        });
    }

    #[Route('/e/{code}/desk/direction/phase', name: 'desk_direction_phase', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function phase(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            // « Lancer » et « passer à la suite » partagent cette route, et
            // c'est l'état de la partie qui les sépare. Le marqueur porte donc
            // le geste **montré** : sans lui, une validation de « Lancer la
            // partie » arrivée après le lancement — second desk, retour
            // d'historique — fermerait la première phase et annulerait ses
            // duels.
            $gesture = $this->programmeGesture($event);
            $engaged = $request->getPayload()->getString('engage');

            if ('' === $engaged) {
                return $this->toEngagement($event, $gesture);
            }

            if ($engaged !== $gesture) {
                return $this->page($event, 'La partie a changé d\'état depuis cet écran : reprends depuis la Direction.');
            }

            try {
                if (self::START === $gesture) {
                    $this->changePhase->start($event);
                } else {
                    $this->changePhase->next($event);
                }
            } catch (InvalidPhase $refusal) {
                // Un refus de programme est une situation de salle — pas assez
                // de monde, plus de phase après — pas un incident : son message
                // est écrit pour être montré tel quel.
                return $this->page($event, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    /**
     * « Relancer la partie » : tout repart de zéro, les joueurs restent (#147).
     *
     * La redirection vise le code de partie de la **partie neuve** — qui est
     * l'ancien, repris — pour que le desk reste à la même adresse.
     */
    #[Route('/e/{code}/desk/direction/restart', name: 'desk_direction_restart', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function restart(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $engaged = $request->getPayload()->getString('engage');

            if ('' === $engaged) {
                return $this->toEngagement($event, self::RESTART);
            }

            // L'écran emporte la partie qu'il a affichée. Un double appui, un
            // second desk, un retour d'historique : tous postent une partie qui
            // n'est plus celle que le code désigne, et le geste ne fait alors
            // rien plutôt que de monter une troisième partie.
            if ($engaged !== $event->getId()->toRfc4122()) {
                return $this->page($event, 'Cette partie a déjà été relancée : reprends depuis la Direction.');
            }

            if (!$this->retyped($event, $request->getPayload()->getString('code'))) {
                return $this->engagement($event, self::RESTART, 'Ce n\'est pas le code de partie de cette partie.');
            }

            try {
                return $this->back(($this->restart)($event));
            } catch (InvalidRestart $refusal) {
                return $this->page($event, $refusal->getMessage());
            }
        });
    }

    #[Route('/e/{code}/desk/direction/forfeit', name: 'desk_direction_forfeit', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function forfeit(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->participantOf($event, $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, 'Ce joueur n\'est pas dans cette partie.');
            }

            if ('' === $request->getPayload()->getString('engage')) {
                return $this->toEngagement($event, self::FORFEIT, $participant);
            }

            ($this->withdraw)($participant);

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/direction/link', name: 'desk_direction_link', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function link(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->participantOf($event, $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, 'Ce joueur n\'est pas dans cette partie.');
            }

            if ('' === $request->getPayload()->getString('engage')) {
                return $this->toEngagement($event, self::LINK, $participant);
            }

            // Le lien est rangé pour un seul affichage, puis on redirige : la
            // page le lit et l'efface, donc il ne survit pas au rechargement —
            // c'était déjà l'intention — et l'écriture se termine par une
            // redirection, seule forme qu'un formulaire puisse rendre sous
            // Turbo. Un `200` rendu ici serait avalé, et le commissaire
            // n'aurait jamais son QR.
            $request->getSession()->set(self::RECOVERY_SLOT, [
                'participant' => $participant->getId()->toRfc4122(),
                'url' => $this->links->issue($participant),
            ]);

            return $this->back($event);
        });
    }

    /**
     * « Faire jouer » : le spectateur entre dans l'appariement du prochain
     * tour (#264). Le greffier le fait, qu'il y ait eu demande ou non.
     */
    #[Route('/e/{code}/desk/direction/admit', name: 'desk_direction_admit', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function admit(string $code, Request $request): Response
    {
        return $this->answer($code, $request, self::ADMIT);
    }

    /** « Refuser » : la demande tombe, le spectateur reste dans le public (#264). */
    #[Route('/e/{code}/desk/direction/decline', name: 'desk_direction_decline', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function decline(string $code, Request $request): Response
    {
        return $this->answer($code, $request, self::DECLINE);
    }

    private function answer(string $code, Request $request, string $gesture): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request, $gesture): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->participantOf($event, $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, 'Ce joueur n\'est pas dans cette partie.');
            }

            if ('' === $request->getPayload()->getString('engage')) {
                return $this->toEngagement($event, $gesture, $participant);
            }

            try {
                if (self::ADMIT === $gesture) {
                    $this->playRequest->admit($participant);
                } else {
                    $this->playRequest->decline($participant);
                }
            } catch (InvalidPlayRequest $refusal) {
                // Deux desks ont répondu à la même demande, ou l'écran a
                // vieilli : le message dit l'état réel.
                return $this->page($event, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    /**
     * L'écran de validation d'un geste, recalculé à chaque rendu.
     *
     * Ce qu'il annonce peut donc vieillir de quelques secondes — c'est déjà la
     * propriété de la page Direction, et le geste relit la base de son côté.
     */
    private function engagement(Event $event, string $gesture, ?string $error = null, ?Participant $participant = null): Response
    {
        $code = $event->getJoinCode()->value;
        $nickname = $participant?->getNickname() ?? '';

        [$title, $engages, $button, $route, $fields] = match ($gesture) {
            self::START => [
                'Lancer la partie',
                // Sans duels (#298), le lancement n'ouvre que des tours
                // d'équipes et leurs marchés.
                $event->playsDuels() ? [
                    'Le catalogue se fige : plus aucun jeu ne s\'ajoute ni ne se retire, sauf un jeu d\'équipe le dimanche.',
                    'Les points et les jetons s\'ouvrent : tours, duels et marchés deviennent possibles.',
                    'La première phase du programme s\'active.',
                ] : [
                    'Le catalogue se fige : un jeu d\'équipe s\'ajoute encore à l\'ouverture des matchs d\'équipe, jusqu\'au premier tour publié.',
                    'Les points et les jetons s\'ouvrent : tours d\'équipes et marchés deviennent possibles.',
                    'La première phase du programme s\'active.',
                ],
                'Confirmer le lancement',
                'desk_direction_phase',
                ['engage' => self::START],
            ],
            self::NEXT => [
                'Passer à la phase suivante',
                $this->closingEngagement($event),
                'Confirmer le passage',
                'desk_direction_phase',
                ['engage' => self::NEXT],
            ],
            self::FORFEIT => [
                'Forfait de '.$nickname,
                [
                    $event->playsDuels()
                        ? $nickname.' sort de l\'appariement : ses duels en suspens sont annulés, et les mises rendues.'
                        : $nickname.' ne joue plus et ne parie plus. Il reste inscrit dans son équipe : les matchs d\'équipe ne changent pas.',
                    'Ses points et ses jetons lui restent, et son classement avec.',
                ],
                'Confirmer le forfait',
                'desk_direction_forfeit',
                ['engage' => self::FORFEIT, 'participant' => $participant?->getId()->toRfc4122() ?? ''],
            ],
            self::LINK => [
                'Nouveau lien pour '.$nickname,
                [
                    'Celui qui ouvrira le lien prendra la place de '.$nickname.'.',
                    'Les sessions de '.$nickname.' seront alors révoquées : son téléphone actuel perdra la partie.',
                    'Le lien vaut dix minutes, et ne sert qu\'une fois.',
                ],
                'Confirmer le nouveau lien',
                'desk_direction_link',
                ['engage' => self::LINK, 'participant' => $participant?->getId()->toRfc4122() ?? ''],
            ],
            self::ADMIT => [
                'Faire jouer '.$nickname,
                $this->admissionEngagement($event, $nickname),
                'Confirmer son entrée',
                'desk_direction_admit',
                ['engage' => self::ADMIT, 'participant' => $participant?->getId()->toRfc4122() ?? ''],
            ],
            self::DECLINE => [
                'Refuser la demande de '.$nickname,
                [
                    $nickname.' reste dans le public : ses mises et ses votes continuent.',
                    'Son téléphone lui dit que la demande n\'est pas validée.',
                ],
                'Confirmer le refus',
                'desk_direction_decline',
                ['engage' => self::DECLINE, 'participant' => $participant?->getId()->toRfc4122() ?? ''],
            ],
            self::RESTART => [
                'Relancer la partie',
                [
                    $event->playsDuels()
                        ? 'Tout repart de zéro : les tours, les duels, les points, les marchés, les mises, les équipes, les votes, les titres et les pénalités.'
                        : 'Tout repart de zéro : les tours d\'équipes, les matchs, les points, les marchés, les mises, les équipes, les slogans, le vote du slogan, les titres et les pénalités.',
                    'Les cagnottes reviennent à la mise de départ.',
                    'Les joueurs restent — même pseudo, même avatar, même camp — et leur téléphone aussi : personne ne retape rien.',
                    'La partie en cours est archivée sous un autre code, et la partie neuve reprend celui-ci.',
                    'La partie neuve revient ouverte, et le mur au lobby : tu la relances quand la salle est prête.',
                ],
                'Confirmer la relance',
                'desk_direction_restart',
                ['engage' => $event->getId()->toRfc4122()],
            ],
            // La route n'accepte que les sept gestes ci-dessus : arriver ici
            // est une faute de programmation, pas une situation de salle.
            default => throw new \LogicException(\sprintf('Geste inconnu : « %s ».', $gesture)),
        };

        return $this->render('desk/engage.html.twig', [
            'event' => $event,
            'title' => $title,
            'engages' => $engages,
            'button' => $button,
            'action' => $this->generateUrl($route, ['code' => $code]),
            'back' => $this->generateUrl('desk_direction', ['code' => $code]),
            'fields' => $fields,
            'retype' => self::RESTART === $gesture,
            // Un geste qui détruit — sortir un joueur, tout relancer — a le
            // bouton rouge du design system, jamais l'or (#163).
            'danger' => \in_array($gesture, [self::FORFEIT, self::RESTART], true),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Ce que l'entrée d'un retardataire engage (#264). Le dimanche, des
     * équipes déjà formées ne le prennent pas d'elles-mêmes : l'écran le dit,
     * et le chemin de sortie est l'onglet qui les compose.
     *
     * @return list<string>
     */
    private function admissionEngagement(Event $event, string $nickname): array
    {
        $engages = $event->playsDuels() ? [
            $nickname.' entre dans l\'appariement : ses duels commencent au prochain tour généré. Un tour déjà publié ne change pas.',
            $nickname.' part de zéro point au classement, et garde ses jetons. Comme tout joueur, plus de mise sur ses propres duels.',
        ] : [
            $nickname.' devient joueur, et garde ses jetons. Comme tout joueur, plus de mise sur les matchs de son équipe.',
        ];

        if ([] !== $this->teams->teams($event)) {
            $engages[] = 'Les équipes sont déjà formées : donne une équipe à '.$nickname.' depuis Les équipes.';
        }

        return $engages;
    }

    /**
     * Le code de partie retapé, lu comme la page d'entrée le lit : casse,
     * espaces et tirets absorbés. Un code illisible est un code faux.
     */
    private function retyped(Event $event, string $raw): bool
    {
        try {
            return JoinCode::fromString($raw)->equals($event->getJoinCode());
        } catch (InvalidJoinCode) {
            return false;
        }
    }

    /** Lancer, ou passer à la suite : c'est l'état de la partie qui tranche. */
    private function programmeGesture(Event $event): string
    {
        return EventStatus::Open === $event->getStatus() ? self::START : self::NEXT;
    }

    /**
     * Un `POST` sans marqueur — un signet, un formulaire d'une version d'avant —
     * repart vers l'écran qui annonce plutôt que d'agir en silence.
     */
    private function toEngagement(Event $event, string $gesture, ?Participant $participant = null): Response
    {
        $parameters = ['code' => $event->getJoinCode()->value, 'gesture' => $gesture];

        if ($participant instanceof Participant) {
            $parameters['participant'] = $participant->getId()->toRfc4122();
        }

        return $this->redirectToRoute('desk_direction_engage', $parameters);
    }

    /**
     * Le lien de reprise rangé par le geste précédent, lu **et effacé**.
     *
     * C'est ce qui lui garde sa propriété d'origine : le QR est là le temps
     * qu'on le scanne, et un rechargement ne le ressort pas.
     *
     * @return array{?Participant, ?string}
     */
    private function claimRecovery(Event $event, Request $request): array
    {
        $session = $request->getSession();
        $stored = $session->get(self::RECOVERY_SLOT);
        $session->remove(self::RECOVERY_SLOT);

        if (!\is_array($stored) || !\is_string($stored['participant'] ?? null) || !\is_string($stored['url'] ?? null)) {
            return [null, null];
        }

        $participant = $this->participantOf($event, $stored['participant']);

        return $participant instanceof Participant ? [$participant, $stored['url']] : [null, null];
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('desk_direction', ['code' => $event->getJoinCode()->value]);
    }

    private function participantOf(Event $event, string $id): ?Participant
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $participant = $this->participants->find(Uuid::fromString($id));

        return $participant instanceof Participant && $participant->getEvent()->getId()->equals($event->getId())
            ? $participant
            : null;
    }

    /**
     * La page de l'onglet. Un refus la re-rend avec son message, en 422.
     */
    private function page(Event $event, ?string $error = null, ?Participant $recovery = null, ?string $url = null): Response
    {
        [$losses, $refunded] = $this->closingCost($event);

        return $this->render('desk/direction.html.twig', [
            'event' => $event,
            'active' => $event->getActivePhase(),
            'following' => $this->changePhase->following($event),
            // Ce qui refuserait le geste du programme, dit avant l'appui : un
            // catalogue trop court pour le vote (#179).
            'blocked' => $this->programmeRefusal($event),
            'losses' => $losses,
            'refunded' => $refunded,
            'participants' => $this->participants->roster($event),
            'requests' => $this->participants->playRequests($event),
            // Faire jouer un spectateur n'a de sens que tant que la partie
            // accueille : ni avant qu'elle ouvre, ni après sa fin (#264).
            'admitting' => $event->welcomesPlayers(),
            'lineage' => $event->lineage(),
            'recovery' => $recovery,
            'recoveryUrl' => $url,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Ce que la clôture de la phase en cours emporterait : les rencontres qui
     * ne se joueront pas, et les marchés qu'on rembourserait avec elles.
     *
     * La cascade passe par les duels — un marché ne connaît pas les phases, il
     * connaît son sujet — donc ce sont les marchés de ces duels-là, ouverts
     * comme fermés, un marché fermé au coup d'envoi rendant ses mises tout
     * autant.
     *
     * Le dimanche, ce sont des matchs d'équipe. Les deux comptes s'additionnent
     * plutôt que de se choisir : le commissaire lit ce qui tombera, pas ce que
     * la phase active laisse deviner (MVP-21).
     *
     * @return array{int, int}
     */
    private function closingCost(Event $event): array
    {
        $active = $event->getActivePhase();
        $doomed = null === $active ? [] : $this->pending->pendingDuelIds($active->getId());
        $doomedMatches = null === $active ? [] : $this->pendingMatches->pendingTeamMatchIds($active->getId());
        $doomedBattles = null === $active ? [] : $this->pendingMatches->pendingTeamBattleIds($active->getId());

        return [
            \count($doomed) + \count($doomedMatches) + \count($doomedBattles),
            ([] === $doomed ? 0 : $this->markets->countRefundableMarketsOfDuels($event, $doomed))
                + ([] === $doomedMatches ? 0 : $this->markets->countRefundableMarketsOfTeamMatches($event, $doomedMatches)),
        ];
    }

    /**
     * Ce que le passage de phase engage, **en phrases** : la même chose que la
     * page Direction annonce au-dessus de son geste, mais sur l'écran qui agit.
     *
     * @return list<string>
     */
    private function closingEngagement(Event $event): array
    {
        $following = $this->changePhase->following($event);
        [$losses, $refunded] = $this->closingCost($event);

        $engages = [\sprintf(
            'La phase en cours se ferme%s.',
            $following instanceof Phase ? \sprintf(', et « %s » s\'ouvre', $following->getLabel()) : '',
        )];

        $engages[] = $losses > 0
            ? \sprintf(
                '%d rencontre%s non jouée%s %s annulée%s, et %d marché%s remboursé%s.',
                $losses,
                $losses > 1 ? 's' : '',
                $losses > 1 ? 's' : '',
                $losses > 1 ? 'seront' : 'sera',
                $losses > 1 ? 's' : '',
                $refunded,
                $refunded > 1 ? 's' : '',
                $refunded > 1 ? 's' : '',
            )
            : 'Rien ne reste en suspens dans la phase en cours.';

        return $engages;
    }

    private function programmeRefusal(Event $event): ?string
    {
        $following = $this->changePhase->following($event);

        if (EventStatus::Open === $event->getStatus()) {
            return $this->changePhase->refusalToStart($event);
        }

        return null !== $following ? $this->changePhase->refusalToOpen($event, $following) : null;
    }
}
