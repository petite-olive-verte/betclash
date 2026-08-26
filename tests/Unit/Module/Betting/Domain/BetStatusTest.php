<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\BetStatus;
use PHPUnit\Framework\TestCase;

/**
 * Ce qu'une mise devient (doc/02-base-de-donnees.md §6). Une seule de ces
 * situations pèse dans la cagnotte, donc dans la cote : la mise encore posée.
 */
final class BetStatusTest extends TestCase
{
    public function testSeuleUneMiseActivePeseDansLaCagnotte(): void
    {
        self::assertTrue(BetStatus::Active->compteDansLaCagnotte());

        foreach ([BetStatus::Withdrawn, BetStatus::Won, BetStatus::Lost, BetStatus::Refunded] as $statut) {
            self::assertFalse($statut->compteDansLaCagnotte());
        }
    }
}
