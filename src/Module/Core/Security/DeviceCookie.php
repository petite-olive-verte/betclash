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
        $existant = $request->cookies->getString(self::NAME);

        return '' === $existant ? \bin2hex(\random_bytes(16)) : $existant;
    }

    public static function create(string $identifiant, bool $secure): Cookie
    {
        return Cookie::create(self::NAME, $identifiant)
            ->withExpires(new \DateTimeImmutable(self::LIFETIME))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($secure)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
}
