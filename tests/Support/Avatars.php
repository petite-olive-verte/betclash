<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Core\Domain\Avatar;

/**
 * Un avatar différent à chaque entrée d'un joueur de test : dans une partie,
 * chacun a le sien, et une salle qui entrerait tout entière en renard serait
 * refusée dès le deuxième.
 */
final class Avatars
{
    private static int $next = 0;

    public static function next(): string
    {
        $keys = Avatar::keys();

        return $keys[self::$next++ % \count($keys)];
    }
}
