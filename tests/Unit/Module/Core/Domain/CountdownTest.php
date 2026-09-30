<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Countdown;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * « Lancement dans … » sous le programme du lobby (#184). Le téléphone recompte
 * chaque seconde en JavaScript ; le serveur rend le premier texte, et les deux
 * doivent dire la même chose.
 */
final class CountdownTest extends TestCase
{
    private const string NOW = '2026-10-10 08:00:00+02:00';

    #[TestDox('Loin du départ, des jours et des heures')]
    public function testDaysAway(): void
    {
        self::assertSame('2 j 3 h', Countdown::label(new \DateTimeImmutable(self::NOW), new \DateTimeImmutable('2026-10-12 11:20:00+02:00')));
    }

    #[TestDox('Le jour même, des heures et des minutes')]
    public function testHoursAway(): void
    {
        self::assertSame('2 h 05', Countdown::label(new \DateTimeImmutable(self::NOW), new \DateTimeImmutable('2026-10-10 10:05:30+02:00')));
    }

    #[TestDox('Dans la dernière heure, les minutes et les secondes')]
    public function testLastHour(): void
    {
        self::assertSame('14 min 07 s', Countdown::label(new \DateTimeImmutable(self::NOW), new \DateTimeImmutable('2026-10-10 08:14:07+02:00')));
    }

    #[TestDox("Passé l'heure, rien à compter")]
    public function testPastTheHour(): void
    {
        self::assertNull(Countdown::label(new \DateTimeImmutable(self::NOW), new \DateTimeImmutable('2026-10-10 08:00:00+02:00')));
    }
}
