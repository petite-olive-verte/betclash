<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Config;

use App\Shared\Config\DuelsConfig;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class DuelsConfigTest extends TestCase
{
    #[TestDox('Le barème se lit par score en manches')]
    public function testTheScaleIsReadByScoreInLegs(): void
    {
        $duels = new DuelsConfig(5, 2, ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0], -3);

        self::assertSame(4, $duels->pointsFor(2, 0));
        self::assertSame(3, $duels->pointsFor(2, 1));
        self::assertSame(1, $duels->pointsFor(1, 2));
        self::assertSame(0, $duels->pointsFor(0, 2));
    }

    #[TestDox('Un score hors barème ne rapporte rien')]
    public function testAScoreOutsideTheScaleEarnsNothing(): void
    {
        $duels = new DuelsConfig(5, 2, ['2-0' => 4], -3);

        self::assertSame(0, $duels->pointsFor(3, 2));
    }
}
