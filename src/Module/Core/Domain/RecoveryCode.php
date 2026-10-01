<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le code de reprise à 4 chiffres (#192, ADR-044) : le joueur le tape depuis
 * un autre téléphone pour reprendre sa place, sans passer par le commissaire.
 *
 * Il n'est gardé que haché. Quatre chiffres ne résistent pas longtemps à qui
 * aurait la base : ce qui les protège, c'est la limite d'essais par pseudo
 * (cinq par quart d'heure), pas le hachage. Il évite seulement qu'un export de
 * la partie les donne en clair.
 */
final class RecoveryCode
{
    private function __construct()
    {
    }

    public static function draw(): string
    {
        return \sprintf('%04d', \random_int(0, 9999));
    }

    public static function hash(string $code): string
    {
        return \password_hash($code, \PASSWORD_BCRYPT, ['cost' => 8]);
    }

    /** Ce que le joueur a tapé est-il son code ? Les espaces ne comptent pas. */
    public static function matches(string $typed, string $hash): bool
    {
        $typed = \str_replace(' ', '', $typed);

        return 1 === \preg_match('/^\d{4}$/', $typed) && \password_verify($typed, $hash);
    }
}
