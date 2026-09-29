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
        $duels = self::edition();

        self::assertSame(4, $duels->pointsFor(3, 0));
        self::assertSame(3, $duels->pointsFor(3, 1));
        self::assertSame(3, $duels->pointsFor(3, 2));
        self::assertSame(1, $duels->pointsFor(2, 3));
        self::assertSame(1, $duels->pointsFor(1, 3));
        self::assertSame(0, $duels->pointsFor(0, 3));
    }

    /**
     * Le barème tronqué ne vient pas d'un fichier d'édition : la configuration
     * refuse désormais un barème qui ne couvre pas son format (#134). Il reste
     * ici parce qu'un `DuelsConfig` se construit aussi à la main, et que le
     * silence du `?? 0` mérite d'être écrit noir sur blanc.
     */
    #[TestDox('Un score hors barème ne rapporte rien')]
    public function testAScoreOutsideTheScaleEarnsNothing(): void
    {
        $duels = new DuelsConfig(3, ['3-0' => 4], -3);

        self::assertSame(0, $duels->pointsFor(3, 2));
    }

    /** Le format de l'édition en cours : 3 manches gagnantes, six scores. */
    private static function edition(): DuelsConfig
    {
        return new DuelsConfig(
            3,
            ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0],
            -3,
        );
    }
}
