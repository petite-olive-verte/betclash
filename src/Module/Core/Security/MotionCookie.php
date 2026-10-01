<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * « Réduire les animations », le réglage du téléphone (#188, artboard
 * « Joueur · Paramètres »).
 *
 * Sans cookie, l'écran suit le réglage système (`prefers-reduced-motion`) ;
 * avec, il coupe pulsations, flèches de cote et entrées, quel que soit le
 * système. Comme le thème, il vit sur le téléphone et se lit dès le premier
 * octet du rendu.
 */
final readonly class MotionCookie
{
    public const string NAME = 'bc_motion';

    public const string REDUCE = 'reduce';

    public static function reduces(Request $request): bool
    {
        return self::REDUCE === $request->cookies->getString(self::NAME);
    }

    public static function create(bool $secure): Cookie
    {
        return self::cookie(self::REDUCE, new \DateTimeImmutable(ThemeCookie::LIFETIME), $secure);
    }

    public static function clear(bool $secure): Cookie
    {
        return self::cookie('', new \DateTimeImmutable('@1'), $secure);
    }

    private static function cookie(string $value, \DateTimeImmutable $expires, bool $secure): Cookie
    {
        return Cookie::create(self::NAME, $value)
            ->withExpires($expires)
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($secure)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
}
