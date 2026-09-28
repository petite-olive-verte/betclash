<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\DuelStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le cycle de vie d'un duel, tel que doc/03-flow-partie.md §3 le dessine.
 * Machine à états pure : elle ne sait rien du marché qui vit à côté.
 */
final class DuelStatusTest extends TestCase
{
    #[TestDox("Un duel annoncé démarre ou s'annule, mais ne se règle pas d'un bond")]
    public function testAnAnnouncedDuelStartsOrIsCancelledButDoesNotSettleInOneLeap(): void
    {
        self::assertTrue(DuelStatus::Announced->canGoTo(DuelStatus::Running));
        self::assertTrue(DuelStatus::Announced->canGoTo(DuelStatus::Cancelled));
        self::assertFalse(DuelStatus::Announced->canGoTo(DuelStatus::Settled));
    }

    #[TestDox("Un duel en cours se règle ou s'annule")]
    public function testARunningDuelSettlesOrIsCancelled(): void
    {
        self::assertTrue(DuelStatus::Running->canGoTo(DuelStatus::Settled));
        self::assertTrue(DuelStatus::Running->canGoTo(DuelStatus::Cancelled));
        self::assertFalse(DuelStatus::Running->canGoTo(DuelStatus::Announced));
    }

    #[TestDox("Un duel réglé ne s'annule qu'après coup")]
    public function testASettledDuelIsOnlyCancelledAfterwards(): void
    {
        self::assertTrue(DuelStatus::Settled->canGoTo(DuelStatus::Cancelled));
        self::assertFalse(DuelStatus::Settled->canGoTo(DuelStatus::Running));
    }

    #[TestDox('Un duel annulé et un joker sont des terminus')]
    public function testACancelledDuelAndAJokerAreTerminals(): void
    {
        foreach (DuelStatus::cases() as $target) {
            self::assertFalse(DuelStatus::Cancelled->canGoTo($target));
            self::assertFalse(DuelStatus::Joker->canGoTo($target));
        }
    }

    #[TestDox('Aucun duel ne revient sur lui-même')]
    public function testNoDuelLoopsBackOnItself(): void
    {
        foreach (DuelStatus::cases() as $status) {
            self::assertFalse($status->canGoTo($status));
        }
    }

    #[TestDox('Chaque état a son libellé pour le desk')]
    public function testEveryStatusHasItsLabelForTheDesk(): void
    {
        foreach (DuelStatus::cases() as $status) {
            self::assertNotSame('', $status->label());
        }

        self::assertSame('Joker', DuelStatus::Joker->label());
    }
}
