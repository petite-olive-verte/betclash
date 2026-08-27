<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\RoundPreview;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'aperçu ne calcule rien : il rend lisible ce que l'appariement a décidé.
 */
final class RoundPreviewTest extends TestCase
{
    #[TestDox("L'aperçu rend les pseudos et les noms de jeux du tour")]
    public function testThePreviewGivesBackTheNicknamesAndGameNamesOfTheRound(): void
    {
        $preview = new RoundPreview(
            3,
            new Pairing([new PairedDuel('alice', 'bob', 'molkky', 2)]),
            ['alice' => 'Alice', 'bob' => 'Bob'],
            ['molkky' => 'Mölkky'],
        );

        self::assertSame(3, $preview->number);
        self::assertSame('Alice', $preview->nicknameOf('alice'));
        self::assertSame('Mölkky', $preview->gameNameOf('molkky'));
    }

    #[TestDox("Un identifiant inconnu se lit tel quel plutôt que de faire tomber l'écran")]
    public function testAnUnknownIdentifierReadsAsItselfRatherThanBringingTheScreenDown(): void
    {
        $preview = new RoundPreview(1, new Pairing([]));

        self::assertSame('fantome', $preview->nicknameOf('fantome'));
        self::assertSame('inconnu', $preview->gameNameOf('inconnu'));
    }

    #[TestDox('Le terrain se lit comme le greffier le cherche des yeux')]
    public function testTheTableReadsAsTheClerkLooksForIt(): void
    {
        self::assertSame('Terrain 1', RoundPreview::tableLabel(1));
        self::assertSame('Terrain 12', RoundPreview::tableLabel(12));
    }
}
