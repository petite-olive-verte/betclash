<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Organizer\Domain;

use App\Module\Organizer\Domain\Moment;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les repères de temps de la vue d'ensemble (#175).
 */
final class MomentTest extends TestCase
{
    #[TestDox('Avant le début, la plus grosse unité qui tienne ; après, plus rien')]
    public function testBeforeTheStartTheBiggestUnitAfterNothing(): void
    {
        $now = new \DateTimeImmutable('2026-10-01 12:00');

        self::assertSame('dans 8 j', Moment::until(new \DateTimeImmutable('2026-10-10 10:00'), $now));
        self::assertSame('dans 5 h', Moment::until(new \DateTimeImmutable('2026-10-01 17:30'), $now));
        self::assertSame('dans 1 min', Moment::until(new \DateTimeImmutable('2026-10-01 12:00:20'), $now));
        self::assertNull(Moment::until(new \DateTimeImmutable('2026-10-01 11:00'), $now));
    }

    #[TestDox("Une arrivée se dit « à l'instant », puis « il y a »")]
    public function testAnArrivalIsSaidJustNowThenAgo(): void
    {
        $now = new \DateTimeImmutable('2026-10-10 10:30');

        self::assertSame('à l\'instant', Moment::since(new \DateTimeImmutable('2026-10-10 10:29:30'), $now));
        self::assertSame('il y a 4 min', Moment::since(new \DateTimeImmutable('2026-10-10 10:26'), $now));
        self::assertSame('il y a 2 h', Moment::since(new \DateTimeImmutable('2026-10-10 08:10'), $now));
    }
}
