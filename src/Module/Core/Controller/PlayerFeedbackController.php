<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Exception\FeedbackNotFiled;
use App\Module\Core\Domain\Exception\InvalidFeedback;
use App\Module\Core\Domain\Feedback;
use App\Module\Core\Domain\FeedbackContext;
use App\Module\Core\Domain\FeedbackKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\FileFeedback;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Un bug, une idée ? » (#249, artboards « Joueur · Retour, saisie » et
 * « Retour, envoyé ») : la feuille « Dis-nous », et ce qu'elle dépose sur
 * GitHub. On y entre depuis « Moi » ou Paramètres, et l'on y revient.
 */
final class PlayerFeedbackController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    /** Le user-agent est tronqué : il sert à reconnaître un téléphone, pas à le pister. */
    private const int USER_AGENT_MAX_LENGTH = 160;

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly FileFeedback $fileFeedback,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.retour_joueur')]
        private readonly RateLimiterFactoryInterface $limiter,
        #[Autowire(service: 'limiter.retour_joueur_global')]
        private readonly RateLimiterFactoryInterface $globalLimiter,
    ) {
    }

    #[Route('/e/{code}/retour', name: 'player_feedback', requirements: ['code' => self::CODE], methods: ['GET', 'POST'])]
    public function sheet(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $from = 'settings' === $request->query->getString('depuis') ? 'settings' : 'me';

            if (!$request->isMethod('POST')) {
                return $this->page($event, $from);
            }

            $payload = $request->getPayload();
            $typed = ['kind' => $payload->getString('kind'), 'summary' => $payload->getString('summary'), 'details' => $payload->getString('details')];

            if (!$this->isCsrfTokenValid('feedback', $payload->getString('_csrf_token'))) {
                return $this->page($event, $from, $typed, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $feedback = Feedback::fromForm($typed['kind'], $typed['summary'], $typed['details']);
            } catch (InvalidFeedback $refused) {
                return $this->page($event, $from, $typed, $refused->getMessage());
            }

            // On regarde sans consommer : seul un ticket parti, ou peut-être
            // parti, compte. Un envoi refusé ou tombé sur la place prise ne
            // doit pas épuiser le quart d'heure du joueur.
            $limiters = [$this->limiter->create($me->getId()->toRfc4122()), $this->globalLimiter->create('betclash')];

            foreach ($limiters as $limiter) {
                if ($limiter->consume(0)->getRemainingTokens() < 1) {
                    return $this->page($event, $from, $typed, 'Tu nous as déjà beaucoup écrit : attends un peu avant le prochain.', Response::HTTP_TOO_MANY_REQUESTS);
                }
            }

            try {
                $ticket = ($this->fileFeedback)($feedback, $this->context($event, $me, $request));
            } catch (FeedbackNotFiled $notFiled) {
                return $this->page($event, $from, $typed, $notFiled->getMessage(), Response::HTTP_SERVICE_UNAVAILABLE);
            }

            foreach ($limiters as $limiter) {
                $limiter->consume();
            }

            $this->addFlash('feedback_ticket', null === $ticket ? '' : (string) $ticket);

            return $this->redirectToRoute('player_feedback_sent', ['code' => $event->getJoinCode()->value] + ('settings' === $from ? ['depuis' => 'settings'] : []));
        });
    }

    #[Route('/e/{code}/retour/envoye', name: 'player_feedback_sent', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function sent(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event): Response => $this->render('player/feedback-sent.html.twig', [
            'event' => $event,
            'back' => $this->back($event, 'settings' === $request->query->getString('depuis') ? 'settings' : 'me'),
        ]));
    }

    private function context(Event $event, Participant $me, Request $request): FeedbackContext
    {
        return new FeedbackContext(
            eventName: $event->getName(),
            joinCode: $event->getJoinCode()->value,
            eventId: $event->getId()->toRfc4122(),
            phase: $event->getActivePhase()?->getLabel(),
            nickname: $me->getNickname(),
            role: $me->getRole()->label(),
            userAgent: \mb_substr($request->headers->get('User-Agent') ?? 'inconnu', 0, self::USER_AGENT_MAX_LENGTH),
            sentAt: $this->clock->now()->setTimezone(new \DateTimeZone($event->getTimezone())),
        );
    }

    /**
     * @param array{kind: string, summary: string, details: string} $typed
     */
    private function page(Event $event, string $from, array $typed = ['kind' => '', 'summary' => '', 'details' => ''], ?string $error = null, int $refusal = Response::HTTP_UNPROCESSABLE_ENTITY): Response
    {
        return $this->render('player/feedback.html.twig', [
            'event' => $event,
            'from' => $from,
            'back' => $this->back($event, $from),
            'kinds' => FeedbackKind::cases(),
            'kind' => FeedbackKind::tryFrom($typed['kind']) ?? FeedbackKind::Bug,
            'summary' => $typed['summary'],
            'details' => $typed['details'],
            'error' => $error,
            'limits' => ['summary' => Feedback::SUMMARY_MAX_LENGTH, 'details' => Feedback::DETAILS_MAX_LENGTH],
        ], new Response(status: null === $error ? Response::HTTP_OK : $refusal));
    }

    private function back(Event $event, string $from): string
    {
        return $this->generateUrl('settings' === $from ? 'player_settings' : 'player_me', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * La fonction est allumée, la partie existe, et ce téléphone en est.
     *
     * @param callable(Event, Participant): Response $then
     */
    private function onEvent(string $code, callable $then): Response
    {
        if (!$this->fileFeedback->isEnabled()) {
            throw new NotFoundHttpException('« Un bug, une idée ? » est éteint : aucun jeton GitHub.');
        }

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
