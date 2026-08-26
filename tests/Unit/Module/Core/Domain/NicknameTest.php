<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Exception\InvalidNickname;
use App\Module\Core\Domain\Nickname;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le pseudo est la seule identité d'un joueur : il doit être lisible, borné,
 * et unique quelle que soit la façon de l'écrire.
 */
final class NicknameTest extends TestCase
{
    public function testLePseudoEstNettoyeSansEtreDeforme(): void
    {
        $pseudo = Nickname::fromString("  Bob   l'Éponge \n");

        self::assertSame("Bob l'Éponge", $pseudo->value);
        self::assertSame("bob l'eponge", $pseudo->key);
        self::assertSame("Bob l'Éponge", (string) $pseudo);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function memesPersonnes(): iterable
    {
        yield 'la casse' => ['Bob', 'BOB'];
        yield 'les accents' => ['Bébé', 'bebe'];
        yield 'les espaces en trop' => ['Jean  Mi', 'jean mi'];
    }

    #[DataProvider('memesPersonnes')]
    public function testDeuxEcrituresDuMemePseudoDonnentLaMemeCle(string $premier, string $second): void
    {
        self::assertSame(Nickname::fromString($premier)->key, Nickname::fromString($second)->key);
    }

    public function testDeuxPseudosDifferentsGardentDesClesDifferentes(): void
    {
        self::assertNotSame(Nickname::fromString('Bob')->key, Nickname::fromString('Bobby')->key);
    }

    public function testUnPseudoTropCourtEstRefuse(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString('B');
    }

    public function testUnPseudoTropLongEstRefuse(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString(\str_repeat('a', Nickname::MAX_LENGTH + 1));
    }

    public function testUnPseudoDeVingtQuatreCaracteresPasse(): void
    {
        $pseudo = Nickname::fromString(\str_repeat('a', Nickname::MAX_LENGTH));

        self::assertSame(Nickname::MAX_LENGTH, \mb_strlen($pseudo->value));
    }

    public function testUnPseudoAvecDesCaracteresDeControleEstRefuse(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString("Bo\x07b");
    }

    public function testLesMotsDeLaMaisonSontReserves(): void
    {
        $this->expectException(InvalidNickname::class);

        Nickname::fromString('Commissaire');
    }

    public function testUnEmojiResteUnPseudoValable(): void
    {
        $pseudo = Nickname::fromString('Bob 🎯');

        self::assertSame('Bob 🎯', $pseudo->value);
    }
}
