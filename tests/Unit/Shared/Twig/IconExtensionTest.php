<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Twig;

use App\Shared\Twig\IconExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les icônes Lucide de l'appli (#165, ADR-037).
 */
final class IconExtensionTest extends TestCase
{
    private IconExtension $icons;

    protected function setUp(): void
    {
        $this->icons = new IconExtension(\dirname(__DIR__, 4).'/assets/icons/lucide');
    }

    #[TestDox('Une clé rend son dessin Lucide inline, décoratif, à la couleur du texte')]
    public function testAKeyRendersItsLucideDrawingInline(): void
    {
        $svg = $this->icons->icon('duel', 24);

        self::assertStringStartsWith('<svg class="icon icon--duel"', $svg);
        self::assertStringContainsString('stroke="currentColor"', $svg);
        self::assertStringContainsString('aria-hidden="true"', $svg);
        // La cible : trois cercles concentriques.
        self::assertSame(3, \substr_count($svg, '<circle'));
    }

    #[TestDox('Le trait garde 1,75 px quelle que soit la taille, comme `absoluteStrokeWidth`')]
    public function testTheStrokeKeepsItsWidthWhateverTheSize(): void
    {
        self::assertStringContainsString('stroke-width="1.75"', $this->icons->icon('duel', 24));
        self::assertStringContainsString('stroke-width="2.625"', $this->icons->icon('duel', 16));
    }

    #[TestDox('Chaque clé déclarée a son dessin')]
    public function testEveryDeclaredKeyHasItsDrawing(): void
    {
        foreach (\array_keys(IconExtension::ICONS) as $key) {
            self::assertStringContainsString('</svg>', $this->icons->icon($key));
        }
    }

    #[TestDox('Une clé inconnue lève plutôt que de laisser un bouton sans icône')]
    public function testAnUnknownKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->icons->icon('licorne');
    }
}
