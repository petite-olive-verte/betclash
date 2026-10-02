<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\AvatarAlreadyTaken;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Exception\NicknameAlreadyTaken;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\DeviceCookie;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\SessionCookie;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\JoinEvent;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'entrée dans la partie : le QR mène ici, on choisit son pseudo, son avatar
 * et son camp — je joue ou je regarde (doc/05-flow-invitation.md §3, artboard
 * « Joueur · Entrée »).
 */
final class JoinController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly JoinEvent $join,
        private readonly ParticipantRepository $participants,
        #[Autowire(service: 'limiter.rejoindre_ip')]
        private readonly RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.rejoindre_appareil')]
        private readonly RateLimiterFactoryInterface $deviceLimiter,
    ) {
    }

    #[Route('/j/{code}', name: 'join', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET', 'POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $device = DeviceCookie::identify($request);
        $response = $this->gate($code, $request, $device);
        $response->headers->setCookie(DeviceCookie::create($device, $request->isSecure()));

        return $response;
    }

    private function gate(string $code, Request $request, string $device): Response
    {
        $limiters = $this->limiters($request, $device);

        foreach ($limiters as $limiter) {
            // On regarde sans consommer : c'est l'essai raté qui coûte, plus bas.
            if ($limiter->consume(0)->getRemainingTokens() < 1) {
                return $this->render('player/too-many-attempts.html.twig', [], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
            }
        }

        $event = $this->events->joinable($code);

        if (null === $event) {
            // Seuls les codes qui ne mènent nulle part coûtent un essai :
            // vingt téléphones derrière le même wifi ne se gênent pas.
            foreach ($limiters as $limiter) {
                $limiter->consume();
            }

            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if ($this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
        }

        if (!$request->isMethod('POST')) {
            return $this->form($event);
        }

        return $this->enter($event, $request);
    }

    private function enter(Event $event, Request $request): Response
    {
        $payload = $request->getPayload();
        $rawNickname = $payload->getString('nickname');
        $avatar = $payload->getString('avatar');
        $role = ParticipantRole::tryFrom($payload->getString('role')) ?? ParticipantRole::Player;

        // Une partie déjà lancée n'apparie plus personne : le retardataire
        // entre comme spectateur (doc/05-flow-invitation.md §4).
        if (EventStatus::Running === $event->getStatus()) {
            $role = ParticipantRole::Spectator;
        }

        if (!$this->isCsrfTokenValid('join', $payload->getString('_csrf_token'))) {
            return $this->form($event, $rawNickname, $avatar, $role, 'Le formulaire a expiré. Recommence.');
        }

        if (!Avatar::exists($avatar)) {
            return $this->form($event, $rawNickname, $avatar, $role, 'Choisis un avatar.');
        }

        try {
            $nickname = Nickname::fromString($rawNickname);
            $joined = ($this->join)($event, $nickname, $avatar, $role, $request->headers->get('User-Agent'));
        } catch (InvalidNickname $rejection) {
            return $this->form($event, $rawNickname, $avatar, $role, $rejection->getMessage());
        } catch (AvatarAlreadyTaken $rejection) {
            // Pris entre l'affichage et l'envoi : la grille revient à jour,
            // sur le premier avatar libre.
            return $this->form($event, $rawNickname, '', $role, avatarError: $rejection->getMessage());
        } catch (NicknameAlreadyTaken $rejection) {
            // Le pseudo est pris : c'est peut-être le sien, sur un autre
            // téléphone. La page propose le code de reprise (#192).
            return $this->form($event, $rawNickname, $avatar, $role, $rejection->getMessage(), claim: true);
        }

        // Le code de reprise, montré une fois en grand sur la page du joueur
        // qui suit (#192, artboard « Joueur · Moment code de reprise »).
        $this->addFlash('recovery_code', $joined->recoveryCode);

        $response = $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
        $response->headers->setCookie(SessionCookie::create($joined->token, $request->isSecure()));

        return $response;
    }

    private function form(
        Event $event,
        string $nickname = '',
        string $avatar = '',
        ?ParticipantRole $role = null,
        ?string $error = null,
        bool $claim = false,
        ?string $avatarError = null,
    ): Response {
        $worn = $this->participants->wornAvatars($event);

        return $this->render('player/join.html.twig', [
            // « C'est toi ? » : le pseudo est pris, le code de reprise peut
            // rendre la place (#192).
            'claim' => $claim,
            'event' => $event,
            'avatars' => Avatar::GLYPHS,
            'nickname' => $nickname,
            // Chacun le sien : ceux des autres sont grisés, et l'entrée propose
            // le premier encore libre.
            'taken' => Avatar::unavailable($worn),
            'avatar' => '' === $avatar || \in_array($avatar, Avatar::unavailable($worn), true) ? Avatar::firstFree($worn) : $avatar,
            'avatarError' => $avatarError,
            'role' => $role ?? ParticipantRole::Player,
            'error' => $error,
        ], new Response(status: null === $error && null === $avatarError ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Deux limiteurs, comme le veut doc/05-flow-invitation.md §2 : l'un par
     * adresse IP, l'autre par appareil.
     *
     * @return list<LimiterInterface>
     */
    private function limiters(Request $request, string $device): array
    {
        return [
            $this->ipLimiter->create($request->getClientIp() ?? 'inconnue'),
            $this->deviceLimiter->create($device),
        ];
    }
}
