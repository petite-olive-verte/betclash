<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidJoinCode;
use App\Module\Core\Domain\JoinCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le code de partie est lu à voix haute et tapé sur un téléphone : il tolère la
 * casse et la ponctuation, mais jamais un caractère ambigu.
 */
final class JoinCodeTest extends TestCase
{
    #[TestDox('Un code tiré au hasard est lisible')]
    public function testARandomlyDrawnCodeIsReadable(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            $code = JoinCode::random();

            self::assertSame(JoinCode::LENGTH, \strlen($code->value));
            self::assertSame(\strlen($code->value), \strspn($code->value, JoinCode::ALPHABET));
        }
    }

    #[TestDox("L'alphabet écarte les caractères ambigus et ne répète rien")]
    public function testTheAlphabetDropsAmbiguousCharactersAndRepeatsNothing(): void
    {
        foreach (['0', 'O', '1', 'I'] as $ambiguous) {
            self::assertStringNotContainsString($ambiguous, JoinCode::ALPHABET);
        }

        $symbols = \str_split(JoinCode::ALPHABET);
        self::assertSame($symbols, \array_values(\array_unique($symbols)));
    }

    #[DataProvider('toleratedInputs')]
    #[TestDox('La saisie est normalisée')]
    public function testInputIsNormalised(string $input, string $expected): void
    {
        self::assertSame($expected, JoinCode::fromString($input)->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function toleratedInputs(): iterable
    {
        yield 'déjà propre' => ['K7PM3X', 'K7PM3X'];
        yield 'en minuscules' => ['k7pm3x', 'K7PM3X'];
        yield 'avec un tiret' => ['K7P-M3X', 'K7PM3X'];
        yield 'avec des espaces' => [' K7P M3X ', 'K7PM3X'];
    }

    #[DataProvider('rejectedInputs')]
    #[TestDox('Une saisie illisible est refusée')]
    public function testUnreadableInputIsRejected(string $input): void
    {
        $this->expectException(InvalidJoinCode::class);

        JoinCode::fromString($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedInputs(): iterable
    {
        yield 'trop court' => ['K7PM3'];
        yield 'trop long' => ['K7PM3XY'];
        yield 'un zéro, donc ambigu' => ['K7PM30'];
        yield 'un O, donc ambigu' => ['K7PM3O'];
        yield 'un caractère hors alphabet' => ['K7PM3@'];
        yield 'vide' => [''];
    }

    #[TestDox('Deux codes se comparent par leur valeur')]
    public function testTwoCodesCompareByValue(): void
    {
        self::assertTrue(JoinCode::fromString('k7pm3x')->equals(JoinCode::fromString('K7PM3X')));
        self::assertFalse(JoinCode::fromString('K7PM3X')->equals(JoinCode::fromString('K7PM3Y')));
        self::assertSame('K7PM3X', (string) JoinCode::fromString('K7PM3X'));
    }
}
