<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\SessionCookie;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\RecoveryLink;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « C'est toi ? » (#192, artboard « Joueur · Entrée, pseudo pris ») : le
 * joueur dont le pseudo est déjà dans la partie tape son code de reprise, et
 * reprend sa place sur ce téléphone. Les autres appareils sont déconnectés,
 * comme avec le lien du commissaire (ADR-014), qui reste le recours.
 *
 * Cinq essais par pseudo et par quart d'heure : c'est ce qui protège quatre
 * chiffres (ADR-044).
 */
final class ResumeController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly RecoveryLink $recovery,
        #[Autowire(service: 'limiter.code_de_reprise')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/j/{code}/reprise', name: 'join_resume', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['POST'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        $payload = $request->getPayload();
        $rawNickname = $payload->getString('nickname');

        if (!$this->isCsrfTokenValid('join', $payload->getString('_csrf_token'))) {
            return $this->refused($event, $rawNickname, 'Le formulaire a expiré. Recommence.');
        }

        try {
            $participant = $this->participants->findOneByNickname($event, Nickname::fromString($rawNickname));
        } catch (InvalidNickname) {
            $participant = null;
        }

        // Un pseudo qui n'est pas dans la partie n'a pas de place à reprendre.
        if (!$participant instanceof Participant) {
            return $this->refused($event, $rawNickname, 'Personne ne joue sous ce pseudo. Entre plutôt dans la partie.');
        }

        $limiter = $this->limiter->create($participant->getId()->toRfc4122());

        if (!$limiter->consume()->isAccepted()) {
            return $this->refused($event, $rawNickname, 'Trop d\'essais pour ce pseudo. Attends un quart d\'heure, ou demande au commissaire un lien de reprise.');
        }

        if (!$participant->hasRecoveryCode($payload->getString('recovery'))) {
            return $this->refused($event, $rawNickname, 'Ce n\'est pas le bon code. Il est dans « Paramètres », sur ton ancien téléphone.');
        }

        $limiter->reset();
        $token = $this->recovery->reopen($participant, $request->headers->get('User-Agent'));

        $response = $this->redirectToRoute('player', ['code' => $event->getJoinCode()->value]);
        $response->headers->setCookie(SessionCookie::create($token, $request->isSecure()));

        return $response;
    }

    /** La page d'entrée, rouverte sur « C'est toi ? » avec ce qui ne va pas. */
    private function refused(Event $event, string $nickname, string $error): Response
    {
        $worn = $this->participants->wornAvatars($event);

        return $this->render('player/join.html.twig', [
            'event' => $event,
            'avatars' => Avatar::GLYPHS,
            'taken' => Avatar::unavailable($worn),
            'nickname' => $nickname,
            'avatar' => Avatar::firstFree($worn),
            'role' => ParticipantRole::Player,
            'error' => null,
            'claim' => true,
            'claimError' => $error,
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
