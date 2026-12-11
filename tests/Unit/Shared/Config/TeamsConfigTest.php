<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Config;

use App\Shared\Config\TeamsConfig;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class TeamsConfigTest extends TestCase
{
    #[TestDox('Une victoire hors manches vaut le meilleur gain du barème')]
    public function testAWinOutsideLegsIsWorthTheBestGainOfTheScale(): void
    {
        $teams = new TeamsConfig(5, 2, ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0]);

        self::assertSame(4, $teams->pointsForAWin());
    }

    #[TestDox('Sans barème, une victoire hors manches vaut un point')]
    public function testWithoutAScaleAWinIsWorthOnePoint(): void
    {
        self::assertSame(1, (new TeamsConfig(5, 2, []))->pointsForAWin());
    }
}
