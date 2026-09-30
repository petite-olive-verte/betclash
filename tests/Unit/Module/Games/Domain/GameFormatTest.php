<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Domain;

use App\Module\Games\Domain\GameFormat;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les deux formats d'un jeu, et les deux parties du desk qu'ils nomment
 * (#149).
 */
final class GameFormatTest extends TestCase
{
    #[TestDox('Chaque format nomme sa partie du desk, avec la clé de son icône')]
    public function testEachFormatNamesItsDeskPartWithItsIcon(): void
    {
        self::assertSame('Duel 1v1', GameFormat::Duel->label());
        self::assertSame('duel', GameFormat::Duel->icon());
        self::assertSame('Duel équipes', GameFormat::Team->label());
        self::assertSame('team', GameFormat::Team->icon());
    }
}
