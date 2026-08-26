<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Un identifiant d'appareil, posé dès la première visite de `/j/{code}`. Il ne
 * sert qu'au limiteur d'essais : c'est le « par cookie » de
 * doc/05-flow-invitation.md §2, celui qui distingue deux téléphones derrière
 * la même adresse IP.
 */
final readonly class DeviceCookie
{
    public const string NAME = 'bc_client';

    public const string LIFETIME = '+30 days';

    public static function identify(Request $request): string
    {
        $existing = $request->cookies->getString(self::NAME);

        return '' === $existing ? \bin2hex(\random_bytes(16)) : $existing;
    }

    public static function create(string $identifier, bool $secure): Cookie
    {
        return Cookie::create(self::NAME, $identifier)
            ->withExpires(new \DateTimeImmutable(self::LIFETIME))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($secure)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
}
