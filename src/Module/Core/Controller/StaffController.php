<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Security\SessionCookie;
use App\Module\Core\Service\EventFinder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Le MVP n'a ni compte ni délégation en base : le greffier et le commissaire
 * se reconnaissent à un mot de passe posé dans `.env` (doc/13-tickets.md §1).
 * Le téléphone qui le donne voit sa session promue staff, et c'est ce que le
 * `EventVoter` lit ensuite.
 */
final class StaffController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly SessionRepository $sessions,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%env(BETCLASH_STAFF_PASSWORD)%')]
        private readonly string $password,
        #[Autowire(service: 'limiter.mot_de_passe_staff')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/e/{code}/staff', name: 'staff', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET', 'POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        if (!$request->isMethod('POST')) {
            return $this->form();
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);
        $limiter = $this->limiter->create($identity->getUserIdentifier());

        if (!$limiter->consume()->isAccepted()) {
            return $this->render('player/too-many-attempts.html.twig', [], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
        }

        $payload = $request->getPayload();

        if (!$this->isCsrfTokenValid('staff', $payload->getString('_csrf_token'))) {
            return $this->form('Le formulaire a expiré. Recommence.');
        }

        if ('' === $this->password || !\hash_equals($this->password, $payload->getString('password'))) {
            return $this->form('Ce n\'est pas le bon mot de passe.');
        }

        $session = $this->sessions->findActiveByTokenHash(
            SessionCookie::hash($request->cookies->getString(SessionCookie::NAME)),
        );

        if (null === $session) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $session->promoteToStaff();
        $this->entityManager->flush();

        return $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
    }

    private function form(?string $error = null): Response
    {
        return $this->render(
            'player/staff.html.twig',
            ['error' => $error],
            new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY),
        );
    }
}
