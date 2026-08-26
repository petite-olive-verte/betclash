<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Avatar;
use PHPUnit\Framework\TestCase;

/**
 * Le catalogue d'avatars est fixe : vingt-quatre glyphes, autant de clés, et
 * aucune surprise quand la base en propose un que l'écran ne connaît pas.
 */
final class AvatarTest extends TestCase
{
    public function testLeCatalogueCompteVingtQuatreAvatarsDistincts(): void
    {
        self::assertCount(24, Avatar::keys());
        self::assertSame(Avatar::keys(), \array_unique(Avatar::keys()));
        self::assertCount(24, \array_unique(\array_values(Avatar::GLYPHS)));
    }

    public function testUneCleDuCatalogueDonneSonGlyphe(): void
    {
        self::assertTrue(Avatar::exists('renard'));
        self::assertSame('🦊', Avatar::glyph('renard'));
    }

    public function testUneCleInconnueNeCassePasLEcran(): void
    {
        self::assertFalse(Avatar::exists('licorne-rose'));
        self::assertSame('🎲', Avatar::glyph('licorne-rose'));
    }
}
