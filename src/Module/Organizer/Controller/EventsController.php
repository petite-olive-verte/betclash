<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidDiscard;
use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Organizer\Domain\Moment;
use App\Module\Organizer\Domain\SetupStep;
use App\Module\Organizer\Service\DiscardEvent;
use App\Module\Organizer\Service\EventAccess;
use App\Module\Organizer\Service\EventSetup;
use App\Module\Organizer\Service\MyEvents;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * « Mes évènements » (#170) et la vue d'ensemble d'une partie (#175) : la
 * maquette « Organisateur Web », sections 2 et 4, où elle s'appelle
 * « Tableau de bord ». Le mot est au desk dans ce dépôt (doc/12).
 */
final class EventsController extends AbstractController
{
    /** Le motif des autres routes à code : `JoinCode` tranche ensuite. */
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** « Derniers arrivés » : de quoi voir la salle se remplir, pas le registre entier. */
    private const int ARRIVALS = 8;

    public function __construct(
        private readonly MyEvents $myEvents,
        private readonly EventAccess $access,
        private readonly EventSetup $setup,
        private readonly ParticipantRepository $participants,
        private readonly CatalogueReaderInterface $catalogue,
        private readonly ChangePhase $phases,
        private readonly ClockInterface $clock,
        private readonly DiscardEvent $discard,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $masterToken,
    ) {
    }

    #[Route('/evenements', name: 'organizer_events', methods: ['GET'])]
    public function list(): Response
    {
        return $this->render('organizer/events.html.twig', ['cards' => $this->myEvents->of($this->organizer())]);
    }

    /**
     * La vue d'ensemble : la salle qui se remplit, l'écran maître, et la
     * phase que le lancement ouvrira. Un brouillon, lui, se reprend dans
     * l'assistant.
     */
    #[Route('/evenements/{code}', name: 'organizer_event', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code): Response
    {
        $event = $this->access->managed($code, $this->organizer());

        if (EventStatus::Draft === $event->getStatus() && $event->isOwnedBy($this->organizer())) {
            return $this->redirectToRoute('organizer_setup', [
                'code' => $event->getJoinCode()->value,
                'step' => SetupStep::reachedIn($event->getSetupStep())->slug(),
            ]);
        }

        return $this->render('organizer/overview.html.twig', [
            'event' => $event,
            'owner' => $event->isOwnedBy($this->organizer()),
            'editable' => $this->setup->isEditable($event),
            'games' => \count($this->catalogue->forDuels($event)) + \count($this->catalogue->forTeams($event)),
            'next' => EventStatus::Open === $event->getStatus() ? $event->getFirstPhase() : null,
            'launch_refusal' => EventStatus::Open === $event->getStatus() ? $this->phases->refusalToStart($event) : null,
            'starts_in' => Moment::until($event->getStartsAt(), $this->clock->now()),
            // L'URL signée du mur : l'organisateur l'ouvre sur l'ordinateur
            // branché au projecteur, sans avoir à connaître le jeton.
            'master_url' => $this->generateUrl('master', ['code' => $event->getJoinCode()->value, 't' => $this->masterToken], UrlGeneratorInterface::ABSOLUTE_URL),
            'join_url' => $this->generateUrl('join', ['code' => $event->getJoinCode()->value], UrlGeneratorInterface::ABSOLUTE_URL),
        ] + $this->roomOf($event));
    }

    #[Route('/evenements/{code}/salle', name: 'organizer_event_room', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function room(string $code): Response
    {
        $event = $this->access->managed($code, $this->organizer());

        return $this->render('organizer/_room.html.twig', ['event' => $event] + $this->roomOf($event));
    }

    /**
     * « Lancer la partie », en deux temps comme au desk (ADR-034) : l'écran
     * dit ce que le lancement engage, et un seul bouton agit. L'équipe lance,
     * greffier compris : ses deux rôles donnent le desk entier (ADR-042).
     */
    #[Route('/evenements/{code}/lancer', name: 'organizer_launch', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function launch(string $code, Request $request): Response
    {
        $event = $this->access->managed($code, $this->organizer());

        if (EventStatus::Open !== $event->getStatus()) {
            return $this->redirectToRoute('organizer_event', ['code' => $event->getJoinCode()->value]);
        }

        $payload = $request->getPayload();

        if (!$request->isMethod('POST') || 'launch' !== $payload->getString('engage')) {
            return $this->launchScreen($event);
        }

        if (!$this->isCsrfTokenValid('organizer_launch', $payload->getString('_csrf_token'))) {
            return $this->launchScreen($event, 'Le formulaire a expiré. Recommence.');
        }

        try {
            $this->phases->start($event);
        } catch (InvalidPhase $refused) {
            return $this->launchScreen($event, $refused->getMessage());
        }

        return $this->redirectToRoute('organizer_event', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * Supprimer une partie qu'on n'a pas lancée (#253, ADR-051), en deux temps
     * comme la relance (#147) : l'écran dit ce que ça fait, et l'on retape le
     * code de partie. Le propriétaire seul : l'équipe gère la partie, elle ne
     * la fait pas disparaître.
     */
    #[Route('/evenements/{code}/supprimer', name: 'organizer_discard', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function discard(string $code, Request $request): Response
    {
        $event = $this->access->owned($code, $this->organizer());

        try {
            $event->refuseDiscardUnlessUnlaunched();
        } catch (InvalidDiscard $refused) {
            return $this->discardScreen($event, $refused->getMessage(), $refused);
        }

        if (!$request->isMethod('POST')) {
            return $this->discardScreen($event);
        }

        $payload = $request->getPayload();

        if (!$this->isCsrfTokenValid('organizer_discard', $payload->getString('_csrf_token'))) {
            return $this->discardScreen($event, 'Le formulaire a expiré. Recommence.');
        }

        if (\strtoupper(\trim($payload->getString('confirmation'))) !== $event->getJoinCode()->value) {
            return $this->discardScreen($event, \sprintf('Ce n\'est pas le code de la partie. Retape %s pour la supprimer.', $event->getJoinCode()->value));
        }

        ($this->discard)($event, $this->organizer());

        return $this->redirectToRoute('organizer_events');
    }

    private function discardScreen(Event $event, ?string $error = null, ?InvalidDiscard $refusal = null): Response
    {
        return $this->render('organizer/discard.html.twig', [
            'event' => $event,
            'error' => $error,
            'refused' => null !== $refusal,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * La salle : le cadre que la vue d'ensemble recharge toutes les quinze
     * secondes. Pas d'abonnement Mercure ici : il réécrirait le cookie
     * d'abonnement du navigateur, et un desk ouvert dans un autre onglet y
     * perdrait ses canaux privés (ADR-043).
     *
     * @return array{room: int, arrivals: list<array{participant: Participant, since: string}>}
     */
    private function roomOf(Event $event): array
    {
        $lobby = $this->participants->lobby($event);
        $now = $this->clock->now();

        return [
            'room' => \count($lobby),
            'arrivals' => \array_map(
                static fn (Participant $participant): array => ['participant' => $participant, 'since' => Moment::since($participant->getJoinedAt(), $now)],
                \array_reverse(\array_slice($lobby, -self::ARRIVALS)),
            ),
        ];
    }

    private function launchScreen(Event $event, ?string $error = null): Response
    {
        return $this->render('organizer/launch.html.twig', [
            'event' => $event,
            'first' => $event->getFirstPhase(),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function organizer(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
