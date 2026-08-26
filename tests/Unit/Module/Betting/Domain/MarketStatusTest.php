<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\MarketStatus;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le cycle de vie d'un marché, tel que doc/06-paris-et-cotes.md §2 le dessine.
 * C'est une machine à états pure : elle ne sait rien d'un duel, elle dit
 * seulement d'où l'on peut aller où.
 */
final class MarketStatusTest extends TestCase
{
    #[TestDox("Un marché ouvert se ferme ou s'annule")]
    public function testAnOpenMarketClosesOrIsVoided(): void
    {
        self::assertTrue(MarketStatus::Open->canGoTo(MarketStatus::Closed));
        self::assertTrue(MarketStatus::Open->canGoTo(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Open->canGoTo(MarketStatus::Settled));
    }

    #[TestDox("Un marché fermé se règle ou s'annule")]
    public function testAClosedMarketSettlesOrIsVoided(): void
    {
        self::assertTrue(MarketStatus::Closed->canGoTo(MarketStatus::Settled));
        self::assertTrue(MarketStatus::Closed->canGoTo(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Closed->canGoTo(MarketStatus::Open));
    }

    #[TestDox("Un marché réglé ne s'annule qu'après coup")]
    public function testASettledMarketIsOnlyVoidedAfterwards(): void
    {
        self::assertTrue(MarketStatus::Settled->canGoTo(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Settled->canGoTo(MarketStatus::Closed));
    }

    #[TestDox('Un marché annulé est un terminus')]
    public function testAVoidedMarketIsATerminus(): void
    {
        foreach (MarketStatus::cases() as $target) {
            self::assertFalse(MarketStatus::Voided->canGoTo($target));
        }
    }

    #[TestDox('Aucun marché ne revient sur lui-même')]
    public function testNoMarketLoopsBackOnItself(): void
    {
        foreach (MarketStatus::cases() as $status) {
            self::assertFalse($status->canGoTo($status));
        }
    }

    #[TestDox('Seul un marché ouvert accepte les mises')]
    public function testOnlyAnOpenMarketAcceptsBets(): void
    {
        self::assertTrue(MarketStatus::Open->acceptsBets());

        foreach ([MarketStatus::Closed, MarketStatus::Settled, MarketStatus::Voided] as $status) {
            self::assertFalse($status->acceptsBets());
        }
    }

    #[TestDox("Chaque état s'annonce sur le badge de la page marché")]
    public function testEveryStateAnnouncesItselfOnTheMarketPageBadge(): void
    {
        self::assertSame('Paris ouverts', MarketStatus::Open->label());
        self::assertSame('En cours', MarketStatus::Closed->label());
        self::assertSame('Terminé', MarketStatus::Settled->label());
        self::assertSame('Remboursé', MarketStatus::Voided->label());
    }
}
