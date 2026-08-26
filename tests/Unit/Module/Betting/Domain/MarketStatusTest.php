<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\MarketStatus;
use PHPUnit\Framework\TestCase;

/**
 * Le cycle de vie d'un marché, tel que doc/06-paris-et-cotes.md §2 le dessine.
 * C'est une machine à états pure : elle ne sait rien d'un duel, elle dit
 * seulement d'où l'on peut aller où.
 */
final class MarketStatusTest extends TestCase
{
    public function testUnMarcheOuvertSeFermeOuSAnnule(): void
    {
        self::assertTrue(MarketStatus::Open->peutAllerVers(MarketStatus::Closed));
        self::assertTrue(MarketStatus::Open->peutAllerVers(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Open->peutAllerVers(MarketStatus::Settled));
    }

    public function testUnMarcheFermeSeRegleOuSAnnule(): void
    {
        self::assertTrue(MarketStatus::Closed->peutAllerVers(MarketStatus::Settled));
        self::assertTrue(MarketStatus::Closed->peutAllerVers(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Closed->peutAllerVers(MarketStatus::Open));
    }

    public function testUnMarcheRegleNeSAnnuleQuApresCoup(): void
    {
        self::assertTrue(MarketStatus::Settled->peutAllerVers(MarketStatus::Voided));
        self::assertFalse(MarketStatus::Settled->peutAllerVers(MarketStatus::Closed));
    }

    public function testUnMarcheAnnuleEstUnTerminus(): void
    {
        foreach (MarketStatus::cases() as $cible) {
            self::assertFalse(MarketStatus::Voided->peutAllerVers($cible));
        }
    }

    public function testAucunMarcheNeRevientSurLuiMeme(): void
    {
        foreach (MarketStatus::cases() as $statut) {
            self::assertFalse($statut->peutAllerVers($statut));
        }
    }

    public function testSeulUnMarcheOuvertAccepteLesMises(): void
    {
        self::assertTrue(MarketStatus::Open->accepteLesMises());

        foreach ([MarketStatus::Closed, MarketStatus::Settled, MarketStatus::Voided] as $statut) {
            self::assertFalse($statut->accepteLesMises());
        }
    }
}
