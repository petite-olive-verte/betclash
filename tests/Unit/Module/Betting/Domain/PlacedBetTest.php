<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;
use App\Module\Betting\Domain\PlacedBet;
use PHPUnit\Framework\TestCase;

/**
 * La mise telle que le domaine la voit : un identifiant, un camp, un montant.
 */
final class PlacedBetTest extends TestCase
{
    public function testUneMiseSeLit(): void
    {
        $mise = new PlacedBet('m1', 'bob', 10);

        self::assertSame('m1', $mise->id);
        self::assertSame('bob', $mise->outcomeId);
        self::assertSame(10, $mise->amount);
    }

    public function testUneMiseNulleEstRefusee(): void
    {
        $this->expectException(InvalidSettlement::class);

        new PlacedBet('m1', 'bob', 0);
    }

    public function testUneMiseSansIdentifiantEstRefusee(): void
    {
        $this->expectException(InvalidSettlement::class);

        new PlacedBet(' ', 'bob', 10);
    }
}
