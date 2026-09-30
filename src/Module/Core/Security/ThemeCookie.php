<?php

declare(strict_types=1);

namespace App\Module\Core\Security;

use App\Module\Core\Domain\Theme;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Le mode que le joueur a choisi depuis sa page Moi (#139).
 *
 * Il vit sur le téléphone, et non sur le participant en base : un joueur n'a
 * qu'un téléphone le jour de l'Olympiade, et un cookie se lit dès le premier
 * octet du rendu — donc pas de scintillement au chargement.
 *
 * `HttpOnly` comme les deux autres cookies du dépôt : personne côté client n'a
 * besoin de le lire, c'est le serveur qui pose l'attribut.
 */
final readonly class ThemeCookie
{
    public const string NAME = 'bc_theme';

    public const string LIFETIME = '+30 days';

    /** Le choix du joueur, ou `null` s'il s'en remet à l'heure de la partie. */
    public static function chosen(Request $request): ?Theme
    {
        return Theme::tryFrom($request->cookies->getString(self::NAME));
    }

    public static function create(Theme $theme, bool $secure): Cookie
    {
        return self::cookie($theme->value, new \DateTimeImmutable(self::LIFETIME), $secure);
    }

    /** Rendre la main à l'heure de la partie, c'est effacer le choix. */
    public static function clear(bool $secure): Cookie
    {
        // Une date déjà passée : c'est ainsi qu'un cookie se retire.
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
