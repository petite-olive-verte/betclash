<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\BetStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce qu'une mise devient (doc/02-base-de-donnees.md §6). Une seule de ces
 * situations pèse dans la cagnotte, donc dans la cote : la mise encore posée.
 */
final class BetStatusTest extends TestCase
{
    #[TestDox('Seule une mise active pèse dans la cagnotte')]
    public function testOnlyAnActiveBetWeighsInThePool(): void
    {
        self::assertTrue(BetStatus::Active->countsInPool());

        foreach ([BetStatus::Withdrawn, BetStatus::Won, BetStatus::Lost, BetStatus::Refunded] as $status) {
            self::assertFalse($status->countsInPool());
        }
    }

    #[TestDox("Une mise en jeu ne s'annonce pas ; les autres disent ce qu'elles sont devenues")]
    public function testABetInPlaySaysNothingWhileTheOthersSayWhatBecameOfThem(): void
    {
        self::assertSame('', BetStatus::Active->label());

        foreach ([BetStatus::Withdrawn, BetStatus::Won, BetStatus::Lost, BetStatus::Refunded] as $status) {
            self::assertNotSame('', $status->label());
        }

        self::assertSame('retirée', BetStatus::Withdrawn->label());
        self::assertSame('gagnée', BetStatus::Won->label());
    }
}
