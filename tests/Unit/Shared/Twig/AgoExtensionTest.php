<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Twig;

use App\Shared\Twig\AgoExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * L'âge d'une mise dans le fil « Sur ce duel » (#162), au format que
 * `ago_controller.js` reprend sur le téléphone.
 */
final class AgoExtensionTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function ages(): iterable
    {
        yield 'quarante secondes' => ['2026-10-10 13:59:20', 'il y a 40 s'];
        yield 'deux minutes et demie' => ['2026-10-10 13:57:30', '2 min'];
        yield 'deux heures' => ['2026-10-10 11:50:00', '2 h'];
        yield "une horloge d'appareil en avance" => ['2026-10-10 14:00:05', 'il y a 0 s'];
    }

    #[DataProvider('ages')]
    #[TestDox("L'âge d'une mise tombée à \$placedAt se lit « \$expected »")]
    public function testAge(string $placedAt, string $expected): void
    {
        $extension = new AgoExtension(new MockClock('2026-10-10 14:00:00'));

        self::assertSame($expected, $extension->ago(new \DateTimeImmutable($placedAt)));
    }
}
