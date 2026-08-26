<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Repository\SessionRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Cookie → empreinte → session non révoquée → participant. C'est toute
 * l'authentification du MVP : pas de compte, pas de mot de passe
 * (doc/04-flow-utilisateurs.md §4.1).
 *
 * Un cookie qui ne mène nulle part n'est pas une erreur : la requête continue
 * sans identité, et l'écran renvoie vers l'entrée par code.
 */
final class SessionCookieAuthenticator extends AbstractAuthenticator
{
    public function __construct(private readonly SessionRepository $sessions)
    {
    }

    public function supports(Request $request): bool
    {
        return $request->cookies->has(SessionCookie::NAME);
    }

    public function authenticate(Request $request): Passport
    {
        $token = $request->cookies->getString(SessionCookie::NAME);
        $session = $this->sessions->findActiveByTokenHash(SessionCookie::hash($token));

        if (null === $session) {
            throw new CustomUserMessageAuthenticationException('Cette session n\'existe plus.');
        }

        if (ParticipantStatus::Kicked === $session->getParticipant()->getStatus()) {
            throw new CustomUserMessageAuthenticationException('Ce participant a été exclu de la partie.');
        }

        $identity = ParticipantIdentity::fromSession($session);

        return new SelfValidatingPassport(
            new UserBadge($identity->getUserIdentifier(), static fn (): ParticipantIdentity => $identity),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return null;
    }
}
