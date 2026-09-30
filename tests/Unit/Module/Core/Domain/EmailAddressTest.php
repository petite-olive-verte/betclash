<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'adresse est toute l'identité d'un compte (#169) : deux écritures d'une même
 * boîte ne doivent faire qu'un seul organisateur.
 */
final class EmailAddressTest extends TestCase
{
    #[TestDox("L'adresse perd ses espaces et ses majuscules")]
    public function testTheAddressLosesItsSpacesAndCapitals(): void
    {
        $address = EmailAddress::fromString('  Camille@Exemple.FR ');

        self::assertSame('camille@exemple.fr', $address->value);
        self::assertSame('camille@exemple.fr', (string) $address);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'vide' => [''];
        yield 'sans arobase' => ['camille.exemple.fr'];
        yield 'sans domaine' => ['camille@'];
        yield 'avec une espace' => ['cam ille@exemple.fr'];
    }

    #[TestDox('Une adresse illisible se refuse : $raw')]
    #[DataProvider('unreadable')]
    public function testAnUnreadableAddressIsRefused(string $raw): void
    {
        $this->expectException(InvalidEmailAddress::class);

        EmailAddress::fromString($raw);
    }

    #[TestDox('Une adresse trop longue pour la colonne se refuse')]
    public function testAnAddressTooLongForTheColumnIsRefused(): void
    {
        $this->expectException(InvalidEmailAddress::class);

        EmailAddress::fromString(\str_repeat('a', 64).'@'.\str_repeat('b', 120).'.fr');
    }
}
