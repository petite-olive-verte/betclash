<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\Exception\AvatarAlreadyTaken;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Exception\NicknameAlreadyTaken;
use App\Module\Core\Domain\Theme;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Session;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Repository\SessionRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\MotionCookie;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Security\SessionCookie;
use App\Module\Core\Security\ThemeCookie;
use App\Module\Core\Service\EditProfile;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\FileFeedback;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les paramètres du téléphone (#188, artboard « Joueur · Paramètres »).
 *
 * Le profil — pseudo et avatar —, l'affichage — le thème de #139 et « réduire
 * les animations » —, et la sortie. Chaque geste est un formulaire classique en
 * POST-redirection-GET, comme le reste du téléphone ; un refus re-rend la page
 * avec son message, en 422.
 *
 * Le thème vivait en bas de « Moi » depuis #139 : il rejoint la page que
 * l'artboard lui donnait.
 */
final class PlayerSettingsController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly SessionRepository $sessions,
        private readonly EditProfile $editProfile,
        private readonly EntityManagerInterface $entityManager,
        private readonly FileFeedback $feedback,
    ) {
    }

    #[Route('/e/{code}/settings', name: 'player_settings', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function show(string $code, Request $request): Response
    {
        return $this->onEvent($code, fn (Event $event, Participant $me): Response => $this->page($event, $me, $request));
    }

    #[Route('/e/{code}/settings/profile', name: 'player_profile', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function profile(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            $payload = $request->getPayload();

            if (!$this->isCsrfTokenValid('settings', $payload->getString('_csrf_token'))) {
                return $this->page($event, $me, $request, 'Le formulaire a expiré. Recommence.', 'profile');
            }

            try {
                ($this->editProfile)($me, $payload->getString('nickname'), $payload->getString('avatar'));
            } catch (InvalidNickname|NicknameAlreadyTaken|AvatarAlreadyTaken $rejection) {
                return $this->page($event, $me, $request, $rejection->getMessage(), 'profile');
            }

            return $this->back($event);
        });
    }

    /**
     * Le joueur pose son mode, ou rend la main à l'heure de la partie (#139).
     *
     * Le choix part dans un cookie que le serveur relira au rendu suivant, et
     * la redirection fait re-rendre le document : l'attribut est posé dès le
     * premier octet, donc rien ne scintille.
     */
    #[Route('/e/{code}/settings/theme', name: 'player_theme', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function theme(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            if (!$this->isCsrfTokenValid('settings', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, $me, $request, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $chosen = Theme::chosen($request->getPayload()->getString('theme'));
            } catch (\ValueError) {
                // Le formulaire n'envoie que les trois valeurs qu'il affiche :
                // autre chose vient d'une requête forgée, et prendre le défaut
                // en silence lui donnerait raison.
                return $this->page($event, $me, $request, 'Ce mode d\'affichage n\'existe pas.');
            }

            $secure = $request->isSecure();
            $response = $this->back($event);
            $response->headers->setCookie(
                null === $chosen ? ThemeCookie::clear($secure) : ThemeCookie::create($chosen, $secure),
            );

            return $response;
        });
    }

    /**
     * « Afficher » le code de reprise (#192). Il n'est gardé que haché : le
     * montrer, c'est en tirer un nouveau, et l'ancien ne vaut plus.
     */
    #[Route('/e/{code}/settings/code', name: 'player_recovery_code', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function recoveryCode(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            if (!$this->isCsrfTokenValid('settings', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, $me, $request, 'Le formulaire a expiré. Recommence.', 'profile');
            }

            $this->addFlash('settings_code', $me->drawRecoveryCode());
            $this->entityManager->flush();

            return $this->back($event);
        });
    }

    /** « Réduire les animations » : un interrupteur, qui rend la main au système quand on l'éteint. */
    #[Route('/e/{code}/settings/motion', name: 'player_motion', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function motion(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            if (!$this->isCsrfTokenValid('settings', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, $me, $request, 'Le formulaire a expiré. Recommence.');
            }

            $secure = $request->isSecure();
            $response = $this->back($event);
            $response->headers->setCookie(
                MotionCookie::reduces($request) ? MotionCookie::clear($secure) : MotionCookie::create($secure),
            );

            return $response;
        });
    }

    /**
     * Quitter la partie : la session de **ce** téléphone est révoquée, son
     * cookie effacé. Le participant reste, avec ses points et sa cagnotte ; le
     * commissaire peut lui rendre sa place par un lien de reprise.
     */
    #[Route('/e/{code}/settings/leave', name: 'player_leave', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function leave(string $code, Request $request): Response
    {
        return $this->onEvent($code, function (Event $event, Participant $me) use ($request): Response {
            if (!$this->isCsrfTokenValid('settings', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, $me, $request, 'Le formulaire a expiré. Recommence.', 'leave');
            }

            $token = $request->cookies->getString(SessionCookie::NAME);
            $session = '' === $token ? null : $this->sessions->findActiveByTokenHash(SessionCookie::hash($token));

            if ($session instanceof Session) {
                $session->revoke();
                $this->entityManager->flush();
            }

            $response = $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
            $response->headers->setCookie(SessionCookie::clear($request->isSecure()));

            return $response;
        });
    }

    /**
     * La page, d'un seul endroit. Un refus la re-rend avec son message, posé
     * dans la carte du geste refusé, en 422.
     *
     * @param 'profile'|'display'|'leave' $refused
     */
    private function page(Event $event, Participant $me, Request $request, ?string $error = null, string $refused = 'display'): Response
    {
        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        return $this->render('player/settings.html.twig', [
            'event' => $event,
            'me' => $me,
            'staff' => $identity->staff,
            'avatars' => Avatar::GLYPHS,
            // Chacun le sien : ceux des autres sont grisés.
            'taken' => Avatar::unavailable($this->participants->wornAvatars($event, $me)),
            'chosen' => ThemeCookie::chosen($request),
            'reduced' => MotionCookie::reduces($request),
            'feedback' => $this->feedback->isEnabled(),
            'error' => $error,
            // Un refus du profil rouvre le formulaire, pour qu'on corrige sans
            // le chercher.
            'refused' => null === $error ? null : $refused,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('player_settings', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * La partie existe, et ce téléphone en est.
     *
     * @param callable(Event, Participant): Response $then
     */
    private function onEvent(string $code, callable $then): Response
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

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        return $then($event, $me);
    }
}
