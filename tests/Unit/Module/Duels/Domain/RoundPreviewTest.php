<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\RoundPreview;
use App\Module\Games\Contract\CatalogueEntry;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L'aperçu ne calcule rien : il rend lisible ce que la rotation a décidé, et il
 * nomme le jeu du tour (#99). Un jeu donne un seul tour, donc il n'y a plus de
 * rang à dire (#133).
 */
final class RoundPreviewTest extends TestCase
{
    #[TestDox("L'aperçu nomme le jeu du tour et les joueurs de ses duels")]
    public function testThePreviewNamesTheGameOfTheRoundAndThePlayersOfItsDuels(): void
    {
        $molkky = new CatalogueEntry(Uuid::v7(), 'Mölkky');

        $preview = new RoundPreview(
            3,
            $molkky,
            new Pairing([new PairedDuel('alice', 'bob', 1)]),
            ['alice' => 'Alice', 'bob' => 'Bob'],
        );

        self::assertSame(3, $preview->number);
        self::assertSame('Mölkky', $preview->game->name);
        self::assertTrue($preview->game->id->equals($molkky->id));
        self::assertSame('Alice', $preview->nicknameOf('alice'));
    }

    #[TestDox("Un identifiant inconnu se lit tel quel plutôt que de faire tomber l'écran")]
    public function testAnUnknownIdentifierReadsAsItselfRatherThanBringingTheScreenDown(): void
    {
        $preview = new RoundPreview(1, new CatalogueEntry(Uuid::v7(), 'Mölkky'), new Pairing([]));

        self::assertSame('fantome', $preview->nicknameOf('fantome'));
    }
}
