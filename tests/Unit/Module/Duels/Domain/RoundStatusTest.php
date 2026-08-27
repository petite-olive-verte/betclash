<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\RoundStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le cycle de vie d'un tour (doc/02-base-de-donnees.md §4).
 */
final class RoundStatusTest extends TestCase
{
    #[TestDox('Un tour en attente ne fait que se publier')]
    public function testAPendingRoundOnlyPublishes(): void
    {
        self::assertSame([RoundStatus::Published], RoundStatus::Pending->nextStatuses());
    }

    #[TestDox('Un tour publié démarre ou se clôt')]
    public function testAPublishedRoundStartsOrCloses(): void
    {
        self::assertTrue(RoundStatus::Published->canGoTo(RoundStatus::Running));
        self::assertTrue(RoundStatus::Published->canGoTo(RoundStatus::Closed));
        self::assertFalse(RoundStatus::Published->canGoTo(RoundStatus::Pending));
    }

    #[TestDox('Un tour clos est un terminus')]
    public function testAClosedRoundIsATerminus(): void
    {
        foreach (RoundStatus::cases() as $target) {
            self::assertFalse(RoundStatus::Closed->canGoTo($target));
        }
    }

    #[TestDox('Chaque état a son libellé pour le desk')]
    public function testEveryStatusHasItsLabelForTheDesk(): void
    {
        foreach (RoundStatus::cases() as $status) {
            self::assertNotSame('', $status->label());
        }

        self::assertSame('Publié', RoundStatus::Published->label());
    }
}
