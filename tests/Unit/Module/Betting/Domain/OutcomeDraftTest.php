<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use App\Module\Betting\Domain\OutcomeDraft;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Le camp tel qu'on le commande à l'ouverture d'un marché : un libellé lisible
 * à trois mètres, et de quoi savoir à qui il renvoie.
 */
final class OutcomeDraftTest extends TestCase
{
    public function testUnCampSurUnJoueurPorteSonPseudo(): void
    {
        $alice = Uuid::v7();
        $camp = OutcomeDraft::joueur('Alice', $alice);

        self::assertSame('Alice', $camp->label);
        self::assertSame($alice, $camp->refParticipantId);
        self::assertNull($camp->refTeamId);
    }

    public function testUnCampABesoinDUnLibelle(): void
    {
        $this->expectException(InvalidMarket::class);

        OutcomeDraft::joueur('   ', Uuid::v7());
    }

    public function testUnLibelleTropLongNeTiendraitPasDansLaColonne(): void
    {
        $this->expectException(InvalidMarket::class);

        OutcomeDraft::joueur(\str_repeat('a', 41), Uuid::v7());
    }
}
