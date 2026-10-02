<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Avatar;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le catalogue d'avatars est fixe : vingt-quatre glyphes, autant de clés, et
 * aucune surprise quand la base en propose un que l'écran ne connaît pas.
 */
final class AvatarTest extends TestCase
{
    #[TestDox('Le catalogue compte vingt-quatre avatars distincts')]
    public function testTheCatalogueHoldsTwentyFourDistinctAvatars(): void
    {
        self::assertCount(24, Avatar::keys());
        self::assertSame(Avatar::keys(), \array_unique(Avatar::keys()));
        self::assertCount(24, \array_unique(\array_values(Avatar::GLYPHS)));
    }

    #[TestDox('Une clé du catalogue donne son glyphe')]
    public function testACatalogueKeyGivesItsGlyph(): void
    {
        self::assertTrue(Avatar::exists('renard'));
        self::assertSame('🦊', Avatar::glyph('renard'));
    }

    #[TestDox("Une clé inconnue ne casse pas l'écran")]
    public function testAnUnknownKeyDoesNotBreakTheScreen(): void
    {
        self::assertFalse(Avatar::exists('licorne-rose'));
        self::assertSame('🎲', Avatar::glyph('licorne-rose'));
    }

    #[TestDox('Un avatar porté par un autre ne se prend plus, et le premier libre est proposé')]
    public function testAWornAvatarIsUnavailableAndTheFirstFreeOneIsOffered(): void
    {
        self::assertSame(['renard', 'hibou'], Avatar::unavailable(['hibou', 'renard', 'renard']));
        self::assertSame('panda', Avatar::firstFree(['hibou', 'renard']));
    }

    #[TestDox('Une partie plus nombreuse que le jeu d\'avatars les partage à nouveau')]
    public function testAGameLargerThanTheSetSharesAvatarsAgain(): void
    {
        self::assertSame([], Avatar::unavailable(Avatar::keys()));
        self::assertSame(Avatar::keys()[0], Avatar::firstFree(Avatar::keys()));
    }
}
