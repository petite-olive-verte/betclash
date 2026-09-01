<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\DuelOutcome;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le fait qu'un duel réglé laisse derrière lui, tel que le classement le lit.
 */
final class DuelOutcomeTest extends TestCase
{
    #[TestDox('Un duel oppose deux joueurs, pas un joueur à lui-même')]
    public function testADuelOpposesTwoPlayersNotAPlayerToThemselves(): void
    {
        $this->expectException(InvalidDuel::class);

        new DuelOutcome('alice', 'alice', 2, 0, 4, 0);
    }

    #[TestDox('Un joueur sans identifiant ne compte nulle part')]
    public function testAPlayerWithoutAnIdentifierCountsNowhere(): void
    {
        $this->expectException(InvalidDuel::class);

        new DuelOutcome('alice', '', 2, 0, 4, 0);
    }

    #[TestDox('Le vaincu ne prend pas plus de manches que le vainqueur')]
    public function testTheLoserDoesNotTakeMoreLegsThanTheWinner(): void
    {
        $this->expectException(InvalidDuel::class);

        new DuelOutcome('alice', 'bob', 1, 2, 4, 0);
    }
}
