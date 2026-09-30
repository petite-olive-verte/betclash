<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Le temps dit à la façon de la vue d'ensemble (#175) : « dans 3 j » avant
 * le début, « il y a 4 min » après une arrivée. Une seule unité, la plus
 * grosse qui tienne : c'est un repère, pas un chronomètre.
 */
final class Moment
{
    /** « dans 3 j », « dans 5 h », « dans 12 min » ; `null` une fois l'heure passée. */
    public static function until(\DateTimeImmutable $moment, \DateTimeImmutable $now): ?string
    {
        $seconds = $moment->getTimestamp() - $now->getTimestamp();

        return $seconds > 0 ? 'dans '.self::span($seconds) : null;
    }

    /** « à l'instant », « il y a 4 min », « il y a 2 h ». */
    public static function since(\DateTimeImmutable $moment, \DateTimeImmutable $now): string
    {
        $seconds = $now->getTimestamp() - $moment->getTimestamp();

        return $seconds < 60 ? 'à l\'instant' : 'il y a '.self::span($seconds);
    }

    private static function span(int $seconds): string
    {
        return match (true) {
            $seconds >= 86400 => \sprintf('%d j', \intdiv($seconds, 86400)),
            $seconds >= 3600 => \sprintf('%d h', \intdiv($seconds, 3600)),
            default => \sprintf('%d min', \max(1, \intdiv($seconds, 60))),
        };
    }
}
