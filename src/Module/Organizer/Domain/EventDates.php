<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Les dates d'une partie, dites comme on les dirait : « 10 & 11 octobre
 * 2026 », « 19 décembre 2026 » (#170). Le mois et l'année ne se répètent que
 * quand ils changent.
 */
final class EventDates
{
    public static function describe(\DateTimeImmutable $startsAt, ?\DateTimeImmutable $endsAt, string $timezone): string
    {
        $zone = new \DateTimeZone($timezone);
        $start = $startsAt->setTimezone($zone);
        $end = $endsAt?->setTimezone($zone);

        if (null === $end || $start->format('Y-m-d') === $end->format('Y-m-d')) {
            return self::format($start, 'd MMMM y');
        }

        if ($start->format('Y-m') === $end->format('Y-m')) {
            return self::format($start, 'd').' & '.self::format($end, 'd MMMM y');
        }

        if ($start->format('Y') === $end->format('Y')) {
            return self::format($start, 'd MMMM').' & '.self::format($end, 'd MMMM y');
        }

        return self::format($start, 'd MMMM y').' & '.self::format($end, 'd MMMM y');
    }

    private static function format(\DateTimeImmutable $date, string $pattern): string
    {
        $formatter = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $date->getTimezone(), null, $pattern);

        return (string) $formatter->format($date);
    }
}
