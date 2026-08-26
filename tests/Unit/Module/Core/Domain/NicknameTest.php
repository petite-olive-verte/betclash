<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Nickname;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le pseudo est la seule identité d'un joueur : il doit être lisible, borné,
 * et unique quelle que soit la façon de l'écrire.
 */
final class NicknameTest extends TestCase
{
    #[TestDox('Le pseudo est nettoyé sans être déformé')]
    public function testTheNicknameIsCleanedWithoutBeingDeformed(): void
    {
        $nickname = Nickname::fromString("  Bob   l'Éponge \n");

        self::assertSame("Bob l'Éponge", $nickname->value);
        self::assertSame("bob l'eponge", $nickname->key);
        self::assertSame("Bob l'Éponge", (string) $nickname);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function samePeople(): iterable
    {
        yield 'la casse' => ['Bob', 'BOB'];
        yield 'les accents' => ['Bébé', 'bebe'];
        yield 'les espaces en trop' => ['Jean  Mi', 'jean mi'];
    }

    #[DataProvider('samePeople')]
    #[TestDox('Deux écritures du même pseudo donnent la même clé')]
    public function testTwoSpellingsOfTheSameNicknameGiveTheSameKey(string $first, string $second): void
    {
        self::assertSame(Nickname::fromString($first)->key, Nickname::fromString($second)->key);
    }

    #[TestDox('Deux pseudos différents gardent des clés différentes')]
    public function testTwoDifferentNicknamesKeepDifferentKeys(): void
    {
        self::assertNotSame(Nickname::fromString('Bob')->key, Nickname::fromString('Bobby')->key);
    }

    #[TestDox('Un pseudo trop court est refusé')]
    public function testATooShortNicknameIsRejected(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString('B');
    }

    #[TestDox('Un pseudo trop long est refusé')]
    public function testATooLongNicknameIsRejected(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString(\str_repeat('a', Nickname::MAX_LENGTH + 1));
    }

    #[TestDox('Un pseudo de vingt-quatre caractères passe')]
    public function testATwentyFourCharacterNicknamePasses(): void
    {
        $nickname = Nickname::fromString(\str_repeat('a', Nickname::MAX_LENGTH));

        self::assertSame(Nickname::MAX_LENGTH, \mb_strlen($nickname->value));
    }

    #[TestDox('Un pseudo avec des caractères de contrôle est refusé')]
    public function testANicknameWithControlCharactersIsRejected(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString("Bo\x07b");
    }

    #[TestDox('Les mots de la maison sont réservés')]
    public function testTheHouseWordsAreReserved(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString('Commissaire');
    }

    #[TestDox('Un emoji reste un pseudo valable')]
    public function testAnEmojiIsStillAValidNickname(): void
    {
        $nickname = Nickname::fromString('Bob 🎯');

        self::assertSame('Bob 🎯', $nickname->value);
    }
}
