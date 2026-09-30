<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Organizer\Domain\EventDates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les dates d'une carte de « Mes évènements » (#170) : le mois et l'année ne
 * se répètent que quand ils changent.
 */
final class EventDatesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function spans(): iterable
    {
        yield 'un seul jour' => ['2026-12-19 14:00', '2026-12-19 22:00', '19 décembre 2026'];
        yield 'sans fin' => ['2026-12-19 14:00', null, '19 décembre 2026'];
        yield 'deux jours du même mois' => ['2026-10-10 09:00', '2026-10-11 18:00', '10 & 11 octobre 2026'];
        yield 'à cheval sur deux mois' => ['2026-09-30 09:00', '2026-10-01 18:00', '30 septembre & 1 octobre 2026'];
        yield 'à cheval sur deux années' => ['2026-12-31 20:00', '2027-01-01 02:00', '31 décembre 2026 & 1 janvier 2027'];
    }

    #[TestDox('$_dataName : $expected')]
    #[DataProvider('spans')]
    public function testTheDatesAreSaidAsOneWouldSayThem(string $start, ?string $end, string $expected): void
    {
        $zone = new \DateTimeZone('Europe/Paris');

        self::assertSame($expected, EventDates::describe(
            new \DateTimeImmutable($start, $zone),
            null === $end ? null : new \DateTimeImmutable($end, $zone),
            'Europe/Paris',
        ));
    }
}
