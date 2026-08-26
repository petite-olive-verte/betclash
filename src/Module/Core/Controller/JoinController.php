<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Exception\NicknameAlreadyTaken;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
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
        #[Autowire(service: 'limiter.rejoindre_ip')]
        private readonly RateLimiterFactoryInterface $limiteurIp,
        #[Autowire(service: 'limiter.rejoindre_appareil')]
        private readonly RateLimiterFactoryInterface $limiteurAppareil,
    ) {
    }

    #[Route('/j/{code}', name: 'rejoindre', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET', 'POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $appareil = DeviceCookie::identify($request);
        $reponse = $this->porte($code, $request, $appareil);
        $reponse->headers->setCookie(DeviceCookie::create($appareil, $request->isSecure()));

        return $reponse;
    }

    private function porte(string $code, Request $request, string $appareil): Response
    {
        $limiteurs = $this->limiteurs($request, $appareil);

        foreach ($limiteurs as $limiteur) {
            // On regarde sans consommer : c'est l'essai raté qui coûte, plus bas.
            if ($limiteur->consume(0)->getRemainingTokens() < 1) {
                return $this->render('joueur/trop-d-essais.html.twig', [], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
            }
        }

        $event = $this->events->joinable($code);

        if (null === $event) {
            // Seuls les codes qui ne mènent nulle part coûtent un essai :
            // vingt téléphones derrière le même wifi ne se gênent pas.
            foreach ($limiteurs as $limiteur) {
                $limiteur->consume();
            }

            return $this->render('joueur/code-inconnu.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if ($this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('partie', ['code' => $event->getJoinCode()->value]);
        }

        if (!$request->isMethod('POST')) {
            return $this->formulaire($event);
        }

        return $this->entre($event, $request);
    }

    private function entre(Event $event, Request $request): Response
    {
        $payload = $request->getPayload();
        $pseudo = $payload->getString('pseudo');
        $avatar = $payload->getString('avatar');
        $role = ParticipantRole::tryFrom($payload->getString('role')) ?? ParticipantRole::Player;

        // Une partie déjà lancée n'apparie plus personne : le retardataire
        // entre comme spectateur (doc/05-flow-invitation.md §4).
        if (EventStatus::Running === $event->getStatus()) {
            $role = ParticipantRole::Spectator;
        }

        if (!$this->isCsrfTokenValid('rejoindre', $payload->getString('_csrf_token'))) {
            return $this->formulaire($event, $pseudo, $avatar, $role, 'Le formulaire a expiré. Recommence.');
        }

        if (!Avatar::exists($avatar)) {
            return $this->formulaire($event, $pseudo, $avatar, $role, 'Choisis un avatar.');
        }

        try {
            $nickname = Nickname::fromString($pseudo);
            $entree = ($this->join)($event, $nickname, $avatar, $role, $request->headers->get('User-Agent'));
        } catch (InvalidNickname|NicknameAlreadyTaken $refus) {
            return $this->formulaire($event, $pseudo, $avatar, $role, $refus->getMessage());
        }

        $reponse = $this->redirectToRoute('partie', ['code' => $event->getJoinCode()->value]);
        $reponse->headers->setCookie(SessionCookie::create($entree->token, $request->isSecure()));

        return $reponse;
    }

    private function formulaire(
        Event $event,
        string $pseudo = '',
        string $avatar = '',
        ?ParticipantRole $role = null,
        ?string $erreur = null,
    ): Response {
        return $this->render('joueur/entrer.html.twig', [
            'event' => $event,
            'avatars' => Avatar::GLYPHS,
            'pseudo' => $pseudo,
            'avatar' => '' === $avatar ? Avatar::keys()[0] : $avatar,
            'role' => $role ?? ParticipantRole::Player,
            'erreur' => $erreur,
        ], new Response(status: null === $erreur ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Deux limiteurs, comme le veut doc/05-flow-invitation.md §2 : l'un par
     * adresse IP, l'autre par appareil.
     *
     * @return list<LimiterInterface>
     */
    private function limiteurs(Request $request, string $appareil): array
    {
        return [
            $this->limiteurIp->create($request->getClientIp() ?? 'inconnue'),
            $this->limiteurAppareil->create($appareil),
        ];
    }
}
