<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Contract;

use App\Module\Betting\Contract\BettorRecord;
use App\Module\Betting\Contract\PlacedTicket;
use App\Module\Betting\Domain\BetStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le bilan du parieur de « Moi » (#187) : plus gros gain, paris gagnés sur
 * paris réglés.
 */
final class BettorRecordTest extends TestCase
{
    #[TestDox("Sans mise réglée, rien n'est gagné et il n'y a pas de plus gros gain")]
    public function testNothingSettled(): void
    {
        $record = BettorRecord::of([self::ticket(BetStatus::Active, 10), self::ticket(BetStatus::Withdrawn, 5)]);

        self::assertNull($record->bestGain);
        self::assertSame(0, $record->won);
        self::assertSame(0, $record->settled);
    }

    #[TestDox('Le plus gros gain est le plus gros net, et seules les mises réglées comptent')]
    public function testBestGainAndRatio(): void
    {
        $record = BettorRecord::of([
            self::ticket(BetStatus::Won, 10, 29),
            self::ticket(BetStatus::Won, 5, 36),
            self::ticket(BetStatus::Lost, 5),
            self::ticket(BetStatus::Refunded, 20, 20),
            self::ticket(BetStatus::Active, 10),
        ]);

        self::assertSame(31, $record->bestGain);
        self::assertSame(2, $record->won);
        self::assertSame(3, $record->settled);
    }

    private static function ticket(BetStatus $status, int $amount, ?int $payout = null): PlacedTicket
    {
        return new PlacedTicket('m', 'Bob', $amount, $status, $payout, 2.0);
    }
}
