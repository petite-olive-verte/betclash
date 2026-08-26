<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use App\Module\Betting\Domain\OutcomeDraft;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Le camp tel qu'on le commande à l'ouverture d'un marché : un libellé lisible
 * à trois mètres, et de quoi savoir à qui il renvoie.
 */
final class OutcomeDraftTest extends TestCase
{
    #[TestDox('Un camp sur un joueur porte son pseudo')]
    public function testAnOutcomeOnAPlayerCarriesItsNickname(): void
    {
        $alice = Uuid::v7();
        $outcome = OutcomeDraft::player('Alice', $alice);

        self::assertSame('Alice', $outcome->label);
        self::assertSame($alice, $outcome->refParticipantId);
        self::assertNull($outcome->refTeamId);
    }

    #[TestDox("Un camp a besoin d'un libellé")]
    public function testAnOutcomeNeedsALabel(): void
    {
        $this->expectException(InvalidMarket::class);

        OutcomeDraft::player('   ', Uuid::v7());
    }

    #[TestDox('Un libellé trop long ne tiendrait pas dans la colonne')]
    public function testATooLongLabelWouldNotFitInTheColumn(): void
    {
        $this->expectException(InvalidMarket::class);

        OutcomeDraft::player(\str_repeat('a', 41), Uuid::v7());
    }
}
