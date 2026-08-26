<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;
use App\Module\Betting\Domain\PlacedBet;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * La mise telle que le domaine la voit : un identifiant, un camp, un montant.
 */
final class PlacedBetTest extends TestCase
{
    #[TestDox('Une mise se lit')]
    public function testABetCanBeRead(): void
    {
        $bet = new PlacedBet('m1', 'bob', 10);

        self::assertSame('m1', $bet->id);
        self::assertSame('bob', $bet->outcomeId);
        self::assertSame(10, $bet->amount);
    }

    #[TestDox('Une mise nulle est refusée')]
    public function testAZeroBetIsRejected(): void
    {
        $this->expectException(InvalidSettlement::class);

        new PlacedBet('m1', 'bob', 0);
    }

    #[TestDox('Une mise sans identifiant est refusée')]
    public function testABetWithoutAnIdentifierIsRejected(): void
    {
        $this->expectException(InvalidSettlement::class);

        new PlacedBet(' ', 'bob', 10);
    }
}
