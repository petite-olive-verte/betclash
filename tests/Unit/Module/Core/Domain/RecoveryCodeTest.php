<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\RecoveryCode;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le code de reprise à 4 chiffres (#192) : tiré au hasard, gardé haché,
 * vérifié tel que le joueur le tape.
 */
final class RecoveryCodeTest extends TestCase
{
    #[TestDox('Un code tiré a quatre chiffres, zéros de tête compris')]
    public function testADrawnCodeHasFourDigits(): void
    {
        for ($draw = 0; $draw < 50; ++$draw) {
            self::assertMatchesRegularExpression('/^\d{4}$/', RecoveryCode::draw());
        }
    }

    #[TestDox('Le bon code passe, un autre non')]
    public function testTheRightCodePasses(): void
    {
        $hash = RecoveryCode::hash('0482');

        self::assertStringNotContainsString('0482', $hash);
        self::assertTrue(RecoveryCode::matches('0482', $hash));
        self::assertFalse(RecoveryCode::matches('0483', $hash));
    }

    #[TestDox('Les espaces tapés autour ne comptent pas, les lettres si')]
    public function testSpacesDoNotCountLettersDo(): void
    {
        $hash = RecoveryCode::hash('4821');

        self::assertTrue(RecoveryCode::matches(' 48 21 ', $hash));
        self::assertFalse(RecoveryCode::matches('482a', $hash));
        self::assertFalse(RecoveryCode::matches('', $hash));
    }
}
