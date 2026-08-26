<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\JoinCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le code de partie est lu à voix haute et tapé sur un téléphone : il tolère la
 * casse et la ponctuation, mais jamais un caractère ambigu.
 */
final class JoinCodeTest extends TestCase
{
    public function testUnCodeTireAuHasardEstLisible(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            $code = JoinCode::random();

            self::assertSame(JoinCode::LENGTH, \strlen($code->value));
            self::assertSame(\strlen($code->value), \strspn($code->value, JoinCode::ALPHABET));
        }
    }

    public function testLAlphabetEcarteLesCaracteresAmbigusEtNeRepeteRien(): void
    {
        foreach (['0', 'O', '1', 'I'] as $ambigu) {
            self::assertStringNotContainsString($ambigu, JoinCode::ALPHABET);
        }

        $symboles = \str_split(JoinCode::ALPHABET);
        self::assertSame($symboles, \array_values(\array_unique($symboles)));
    }

    #[DataProvider('saisiesTolerees')]
    public function testLaSaisieEstNormalisee(string $saisie, string $attendu): void
    {
        self::assertSame($attendu, JoinCode::fromString($saisie)->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function saisiesTolerees(): iterable
    {
        yield 'déjà propre' => ['K7PM3X', 'K7PM3X'];
        yield 'en minuscules' => ['k7pm3x', 'K7PM3X'];
        yield 'avec un tiret' => ['K7P-M3X', 'K7PM3X'];
        yield 'avec des espaces' => [' K7P M3X ', 'K7PM3X'];
    }

    #[DataProvider('saisiesRefusees')]
    public function testUneSaisieIllisibleEstRefusee(string $saisie): void
    {
        $this->expectException(InvalidJoinCode::class);

        JoinCode::fromString($saisie);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function saisiesRefusees(): iterable
    {
        yield 'trop court' => ['K7PM3'];
        yield 'trop long' => ['K7PM3XY'];
        yield 'un zéro, donc ambigu' => ['K7PM30'];
        yield 'un O, donc ambigu' => ['K7PM3O'];
        yield 'un caractère hors alphabet' => ['K7PM3@'];
        yield 'vide' => [''];
    }

    public function testDeuxCodesSeComparentParLeurValeur(): void
    {
        self::assertTrue(JoinCode::fromString('k7pm3x')->equals(JoinCode::fromString('K7PM3X')));
        self::assertFalse(JoinCode::fromString('K7PM3X')->equals(JoinCode::fromString('K7PM3Y')));
        self::assertSame('K7PM3X', (string) JoinCode::fromString('K7PM3X'));
    }
}
