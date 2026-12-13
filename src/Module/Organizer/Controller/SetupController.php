<?php

declare(strict_types=1);

namespace App\Module\Organizer\Controller;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Domain\Exception\InvalidStaffPassword;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\StaffPassword;
use App\Module\Core\Domain\StaffRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Games\Contract\CatalogueEditorInterface;
use App\Module\Games\Contract\GameDraft;
use App\Module\Organizer\Domain\EventDetails;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Module\Organizer\Domain\GamesMode;
use App\Module\Organizer\Domain\PhasePlan;
use App\Module\Organizer\Domain\Programme;
use App\Module\Organizer\Domain\RulesForm;
use App\Module\Organizer\Domain\SetupStep;
use App\Module\Organizer\Service\EventAccess;
use App\Module\Organizer\Service\EventSetup;
use App\Module\Organizer\Service\Recap;
use App\Module\Organizer\Service\StaffTeam;
use App\Module\Titles\Contract\TitleOptionsReaderInterface;
use App\Shared\Config\BetclashConfig;
use App\Shared\Config\InvalidRules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * L'assistant de création d'un évènement, ses six étapes (#172 à #175) : la maquette
 * « Organisateur Web », section 3. Chaque « Continuer » enregistre le
 * brouillon ; les boutons d'une étape (ajouter, monter, retirer une phase)
 * enregistrent aussi, puis rendent la même étape.
 *
 * Le contrôleur reçoit et rend. Ce que valent les formulaires, c'est
 * `EventDetails`, `Programme` et `RulesForm` qui le disent ; ce qui s'écrit,
 * c'est `EventSetup`.
 */
final class SetupController extends AbstractController
{
    /** Le motif des autres routes à code : `JoinCode` tranche ensuite. */
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    private const string EXPIRED = 'Le formulaire a expiré. Recommence.';

    public function __construct(
        private readonly EventSetup $setup,
        private readonly EventAccess $access,
        private readonly StaffTeam $team,
        private readonly Recap $recap,
        private readonly BetclashConfig $config,
        private readonly CatalogueEditorInterface $catalogue,
        private readonly TitleOptionsReaderInterface $titleOptions,
    ) {
    }

    #[Route('/evenements/nouveau', name: 'organizer_event_new', methods: ['GET', 'POST'], priority: 1)]
    public function new(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->eventStep(null, []);
        }

        $form = $request->request->all();

        if (!$this->isCsrfTokenValid('organizer_setup', $request->request->getString('_csrf_token'))) {
            return $this->eventStep(null, $form, self::EXPIRED);
        }

        try {
            $event = $this->setup->create(
                $this->organizer(),
                EventDetails::fromForm($form, $this->config->event->timezone),
                EventMode::tryFrom($request->request->getString('mode')) ?? EventMode::Olympiade,
            );
        } catch (InvalidSetup $refused) {
            return $this->eventStep(null, $form, $refused->getMessage());
        }

        return $this->toStep($event, SetupStep::Format);
    }

    #[Route('/evenements/{code}/assistant/{step}', name: 'organizer_setup', requirements: ['code' => self::CODE, 'step' => '[a-z]+'], methods: ['GET', 'POST'])]
    public function step(string $code, string $step, Request $request): Response
    {
        $event = $this->access->owned($code, $this->organizer());
        $current = SetupStep::fromSlug($step);

        if (null === $current) {
            throw new NotFoundHttpException('Cette étape de l\'assistant n\'existe pas.');
        }

        // L'équipe se compose même quand la salle est pleine : elle ne touche
        // ni aux points ni aux jetons (#174).
        if (SetupStep::Staff !== $current && !$this->setup->isEditable($event)) {
            return $this->redirectToRoute('organizer_event', ['code' => $event->getJoinCode()->value]);
        }

        $form = $request->request->all();

        if (!$request->isMethod('POST')) {
            return SetupStep::Event === $current ? $this->eventStep($event, []) : $this->page($current, $event);
        }

        if (!$this->isCsrfTokenValid('organizer_setup', $request->request->getString('_csrf_token'))) {
            return SetupStep::Event === $current ? $this->eventStep($event, $form, self::EXPIRED) : $this->page($current, $event, self::EXPIRED);
        }

        try {
            $gesture = match ($current) {
                SetupStep::Event => $this->saveEvent($event, $form),
                SetupStep::Format => $this->saveFormat($event, $request->request->getString('action'), $form),
                SetupStep::Scoring => $this->saveScoring($event, $form),
                SetupStep::Games => $this->saveGames($event, $request->request->getString('action'), $form),
                SetupStep::Staff => $this->saveStaff($event, $request->request->getString('action'), $form, $request->getClientIp() ?? ''),
                SetupStep::Recap => $this->openLobby($event, $request->request->getString('action')),
            };
        } catch (InvalidSetup|InvalidRules $refused) {
            return SetupStep::Event === $current
                ? $this->eventStep($event, $form, $refused->getMessage())
                : $this->page($current, $event, $refused->getMessage(), ['submitted' => $form]);
        }

        // Un geste de l'étape (ajouter, monter, retirer) la rend à nouveau ;
        // « Continuer » passe à la suivante.
        return '' === $gesture ? $this->onward($event, $current) : $this->toStep($event, $current);
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private function saveEvent(Event $event, array $form): string
    {
        $this->setup->describe($event, EventDetails::fromForm($form, $event->getTimezone()));

        return '';
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private function saveFormat(Event $event, string $gesture, array $form): string
    {
        $programme = $this->setup->programmeOf($event)
            ->withEdits(\is_array($form['phases'] ?? null) ? $form['phases'] : [], $event->getTimezone())
            ->apply($gesture, \is_string($form['add'] ?? null) ? $form['add'] : '');

        $this->setup->reshape($event, $programme);
        $this->setup->changeRules($event, RulesForm::format($event->getRules(), $form));

        return $gesture;
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private function saveScoring(Event $event, array $form): string
    {
        $this->setup->changeRules($event, RulesForm::titles(RulesForm::scoring($event->getRules(), $form), $form, $this->setup->titlesFor($event, $this->titleOptions->options())));

        return '';
    }

    /**
     * L'étape 4 : le mode choisi s'enregistre à chaque envoi, puis le geste
     * éventuel touche le catalogue.
     *
     * @param array<array-key, mixed> $form
     */
    private function saveGames(Event $event, string $gesture, array $form): string
    {
        $mode = GamesMode::tryFrom(\is_string($form['games_mode'] ?? null) ? $form['games_mode'] : '');

        if (null !== $mode) {
            $this->setup->chooseGamesMode($event, $mode);
        }

        // Le mode de score et les paris de chaque jeu de la liste (#276),
        // enregistrés à chaque envoi comme le mode du catalogue : un réglage
        // changé puis « Continuer » ne se perd pas.
        foreach (\is_array($form['settings'] ?? null) ? $form['settings'] : [] as $id => $settings) {
            if (!\is_string($id) || !Uuid::isValid($id) || !\is_array($settings)) {
                continue;
            }

            $refusal = $this->catalogue->configure(
                $event,
                Uuid::fromString($id),
                \is_string($settings['scoring'] ?? null) ? $settings['scoring'] : '',
                \is_string($settings['betting'] ?? null) ? $settings['betting'] : '',
            );

            if (null !== $refusal) {
                throw new InvalidSetup($refusal);
            }
        }

        if ('game:add' === $gesture) {
            $refusal = $this->catalogue->add($event, GameDraft::fromForm(\is_array($form['game'] ?? null) ? $form['game'] : []));

            if (null !== $refusal) {
                throw new InvalidSetup($refusal);
            }
        } elseif (1 === \preg_match('/^game:retire:(.+)$/', $gesture, $match) && Uuid::isValid($match[1])) {
            $this->catalogue->retire($event, Uuid::fromString($match[1]));
        } elseif ('game:olympiade' === $gesture) {
            $this->catalogue->takeOverTheOlympiadeGames($event);
        } elseif ('game:christmas' === $gesture) {
            $this->catalogue->takeOverTheChristmasGames($event);
        }

        return $gesture;
    }

    /**
     * L'étape 5 : les rôles modifiés s'enregistrent à chaque envoi, puis le
     * geste éventuel invite ou retire.
     *
     * @param array<array-key, mixed> $form
     */
    private function saveStaff(Event $event, string $gesture, array $form, string $ip): string
    {
        $rows = \is_array($form['members'] ?? null) ? $form['members'] : [];

        // Indexés par identifiant et non par rang : un autre onglet a pu
        // retirer quelqu'un entre l'affichage et l'envoi.
        foreach ($this->team->of($event) as $member) {
            $row = \is_array($rows[$member->getId()->toRfc4122()] ?? null) ? $rows[$member->getId()->toRfc4122()] : [];
            $role = StaffRole::tryFrom(\is_string($row['role'] ?? null) ? $row['role'] : '');

            if (null !== $role && $role !== $member->getRole()) {
                $this->team->assign($event, $member->getId(), $role);
            }
        }

        if ('staff:invite' === $gesture) {
            $invite = \is_array($form['invite'] ?? null) ? $form['invite'] : [];

            try {
                $email = EmailAddress::fromString(\is_string($invite['email'] ?? null) ? $invite['email'] : '');
            } catch (InvalidEmailAddress $refused) {
                throw new InvalidSetup($refused->getMessage());
            }

            $role = StaffRole::tryFrom(\is_string($invite['role'] ?? null) ? $invite['role'] : '') ?? StaffRole::Commissioner;
            $this->team->invite($event, $this->organizer(), $email, $role, $ip);
        } elseif (1 === \preg_match('/^staff:revoke:(.+)$/', $gesture, $match) && Uuid::isValid($match[1])) {
            $this->team->revoke($event, Uuid::fromString($match[1]));
        } elseif ('staff:password' === $gesture) {
            try {
                $password = StaffPassword::fromString(\is_string($form['staff_password'] ?? null) ? $form['staff_password'] : '');
            } catch (InvalidStaffPassword $refused) {
                throw new InvalidSetup($refused->getMessage());
            }

            $this->team->changePassword($event, $password);
        }

        return $gesture;
    }

    /** L'étape 6 : « Ouvrir le lobby », puis le tableau de bord. */
    private function openLobby(Event $event, string $gesture): string
    {
        if ('open' === $gesture) {
            $missing = $this->recap->missing($event);

            if ([] !== $missing) {
                throw new InvalidSetup($missing[0]);
            }

            $this->setup->openLobby($event);
        }

        return '';
    }

    private function onward(Event $event, SetupStep $step): Response
    {
        $next = $step->next();

        if (null === $next) {
            // Après le récap, le tableau de bord de la partie.
            return $this->redirectToRoute('organizer_event', ['code' => $event->getJoinCode()->value]);
        }

        $this->setup->reach($event, $next);

        return $this->toStep($event, $next);
    }

    private function toStep(Event $event, SetupStep $step): Response
    {
        return $this->redirectToRoute('organizer_setup', ['code' => $event->getJoinCode()->value, 'step' => $step->slug()]);
    }

    /**
     * @param array<array-key, mixed> $form ce qui a été saisi, à rendre tel quel après un refus
     */
    private function eventStep(?Event $event, array $form, ?string $error = null): Response
    {
        $timezone = new \DateTimeZone($event?->getTimezone() ?? $this->config->event->timezone);
        $field = static fn (string $key, ?string $stored): string => \is_scalar($form[$key] ?? null) ? (string) $form[$key] : (string) $stored;

        return $this->page(SetupStep::Event, $event, $error, ['values' => [
            'name' => $field('name', $event?->getName()),
            'subtitle' => $field('subtitle', $event?->getEdition()),
            'starts_at' => $field('starts_at', $event?->getStartsAt()->setTimezone($timezone)->format(EventDetails::INPUT_FORMAT)),
            'ends_at' => $field('ends_at', $event?->getEndsAt()?->setTimezone($timezone)->format(EventDetails::INPUT_FORMAT)),
            'venue' => $field('venue', $event?->getVenue()),
        ],
            // Le mode se choisit à la création, puis se lit (#298).
            'event_modes' => EventMode::cases(),
            'event_mode' => $event?->getMode() ?? EventMode::tryFrom(\is_string($form['mode'] ?? null) ? $form['mode'] : '') ?? EventMode::Olympiade,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function page(SetupStep $step, ?Event $event, ?string $error = null, array $context = []): Response
    {
        $context += [
            'event' => $event,
            'step' => $step,
            'steps' => SetupStep::cases(),
            'error' => $error,
            'limits' => [
                'name' => EventDetails::NAME_MAX_LENGTH,
                'subtitle' => EventDetails::SUBTITLE_MAX_LENGTH,
                'venue' => EventDetails::VENUE_MAX_LENGTH,
                'label' => PhasePlan::LABEL_MAX_LENGTH,
            ],
        ];

        if (null !== $event && SetupStep::Format === $step) {
            $context += [
                'programme' => $this->setup->programmeOf($event),
                'addable' => Programme::addableIn($event->getMode()),
                'max_legs' => RulesForm::MAX_LEGS_TO_WIN,
                'kind_labels' => \array_combine(
                    \array_map(static fn (PhaseKind $kind): string => $kind->value, PhaseKind::cases()),
                    \array_map(PhasePlan::labelFor(...), PhaseKind::cases()),
                ),
            ];
        }

        if (null !== $event && SetupStep::Games === $step) {
            $submitted = \is_array($context['submitted'] ?? null) ? $context['submitted'] : [];
            $context += [
                'games' => $this->catalogue->games($event),
                'modes' => GamesMode::cases(),
                'mode' => $this->setup->gamesModeOf($event),
                'game' => GameDraft::fromForm(\is_array($submitted['game'] ?? null) ? $submitted['game'] : []),
                // Aux Jeux de Noël Lyve (#298), tout jeu se joue en équipe, aux
                // points ou au dernier survivant : ni 1v1 ni manches à offrir.
                'formats' => $event->getMode()->isChristmas()
                    ? \array_intersect_key($this->catalogue->formats(), ['team' => true])
                    : $this->catalogue->formats(),
                'scorings' => $event->getMode()->isChristmas()
                    ? \array_diff_key($this->catalogue->scorings(), ['legs' => true])
                    : $this->catalogue->scorings(),
            ];
        }

        if (null !== $event && SetupStep::Staff === $step) {
            $submitted = \is_array($context['submitted'] ?? null) ? $context['submitted'] : [];
            $invite = \is_array($submitted['invite'] ?? null) ? $submitted['invite'] : [];
            $context += [
                'members' => $this->team->of($event),
                'invite' => ['email' => \is_string($invite['email'] ?? null) ? $invite['email'] : '', 'role' => \is_string($invite['role'] ?? null) ? $invite['role'] : ''],
            ];
        }

        if (null !== $event && SetupStep::Recap === $step) {
            $context += [
                'lines' => $this->recap->lines($event),
                'missing' => $this->recap->missing($event),
                'join_url' => $this->generateUrl('join', ['code' => $event->getJoinCode()->value], UrlGeneratorInterface::ABSOLUTE_URL),
            ];
        }

        if (null !== $event && SetupStep::Scoring === $step) {
            $context += [
                'team_matches' => $this->setup->programmeOf($event)->has(PhaseKind::TeamMatches),
                'title_choices' => RulesForm::titleChoices($event->getRules(), $this->setup->titlesFor($event, $this->titleOptions->options()), \is_array($context['submitted'] ?? null) ? $context['submitted'] : []),
            ];
        }

        return $this->render(
            \sprintf('organizer/setup/%s.html.twig', $step->template()),
            $context,
            new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY),
        );
    }

    private function organizer(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
