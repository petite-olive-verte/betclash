<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * Le cookie de session anonyme : un jeton de 256 bits, dont la base ne garde
 * que l'empreinte (doc/04-flow-utilisateurs.md §4.1).
 *
 * La cible nomme le cookie par évènement (`bc_session_{slug}`) ; le MVP n'en
 * fait tourner qu'un à la fois, donc un seul nom suffit.
 */
final readonly class SessionCookie
{
    public const string NAME = 'bc_session';

    public const string LIFETIME = '+30 days';

    public static function newToken(): string
    {
        return \bin2hex(\random_bytes(32));
    }

    public static function hash(string $token): string
    {
        return \hash('sha256', $token);
    }

    public static function create(string $token, bool $secure): Cookie
    {
        return Cookie::create(self::NAME, $token)
            ->withExpires(new \DateTimeImmutable(self::LIFETIME))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($secure)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    /** Quitter la partie, c'est effacer le cookie de ce téléphone (#188). */
    public static function clear(bool $secure): Cookie
    {
        return Cookie::create(self::NAME, '')
            ->withExpires(new \DateTimeImmutable('@1'))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSecure($secure)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
}
