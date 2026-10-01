<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\SnakeDraft;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * L'ordre du draft des capitaines (#193) : un serpent, le capitaine le moins
 * bien classé choisit le premier.
 */
final class SnakeDraftTest extends TestCase
{
    #[TestDox('Le dernier capitaine choisit le premier')]
    public function testTheLastCaptainPicksFirst(): void
    {
        self::assertSame(3, SnakeDraft::nextSeed([1 => 1, 2 => 1, 3 => 1], 4));
    }

    #[TestDox("L'ordre serpente : 3, 2, 1, puis 1, 2, 3")]
    public function testTheOrderSnakes(): void
    {
        $members = [1 => 1, 2 => 1, 3 => 1];
        $order = [];

        for ($pick = 0; $pick < 6; ++$pick) {
            $seed = SnakeDraft::nextSeed($members, 4);
            self::assertNotNull($seed);
            $order[] = $seed;
            ++$members[$seed];
        }

        self::assertSame([3, 2, 1, 1, 2, 3], $order);
    }

    #[TestDox('Une équipe pleine passe son tour')]
    public function testAFullTeamSkipsItsTurn(): void
    {
        // Un choix est fait : c'est au tour de l'équipe 2, que le commissaire
        // a complétée à la main. Elle passe, l'équipe 1 enchaîne.
        self::assertSame(1, SnakeDraft::nextSeed([1 => 1, 2 => 2, 3 => 1], 2));
    }

    #[TestDox('Toutes les équipes pleines : le draft est fini')]
    public function testAllFullEndsTheDraft(): void
    {
        self::assertNull(SnakeDraft::nextSeed([1 => 2, 2 => 2], 2));
    }

    #[TestDox('Le numéro du choix compte les joueurs placés, capitaines exclus')]
    public function testThePickNumberCountsPlacedPlayers(): void
    {
        self::assertSame(1, SnakeDraft::pickNumber([1 => 1, 2 => 1]));
        self::assertSame(4, SnakeDraft::pickNumber([1 => 3, 2 => 2]));
    }
}
