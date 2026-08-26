<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidMarket;
use App\Module\Betting\Domain\Exception\InvalidMarketTransition;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\OutcomeDraft;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Entity\Outcome;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les invariants d'un marché, refusés dès l'entité : un marché ne saute pas
 * d'état, ne se règle pas sur un camp étranger, et ne s'annule pas sans motif
 * (doc/06-paris-et-cotes.md §2, doc/01-architecture.md §3.3).
 */
final class MarketTest extends TestCase
{
    public function testUnMarcheNaitOuvert(): void
    {
        $marche = $this->marche();

        self::assertSame(MarketStatus::Open, $marche->getStatus());
        self::assertTrue($marche->accepteLesMises());
        self::assertNull($marche->getClosedAt());
    }

    public function testLaPremiereMancheFermeLeMarche(): void
    {
        $marche = $this->marche();
        $marche->close();

        self::assertSame(MarketStatus::Closed, $marche->getStatus());
        self::assertNotNull($marche->getClosedAt());
        self::assertFalse($marche->accepteLesMises());
    }

    public function testUnMarcheDejaFermeNeSeRefermePas(): void
    {
        $marche = $this->marche();
        $marche->close();

        $this->expectException(InvalidMarketTransition::class);

        $marche->close();
    }

    public function testUnMarcheOuvertNeSeRegleQuUneFoisFerme(): void
    {
        $marche = $this->marche();
        $alice = new Outcome($marche, OutcomeDraft::joueur('Alice', Uuid::v7()), 0);

        $this->expectException(InvalidMarketTransition::class);

        $marche->settle($alice);
    }

    public function testLeReglementFigeLeCampGagnant(): void
    {
        $marche = $this->marche();
        $alice = new Outcome($marche, OutcomeDraft::joueur('Alice', Uuid::v7()), 0);
        $marche->close();
        $marche->settle($alice);

        self::assertSame(MarketStatus::Settled, $marche->getStatus());
        self::assertSame($alice, $marche->getWinningOutcome());
        self::assertNotNull($marche->getSettledAt());
    }

    public function testUnMarcheNeSeReglePasSurLeCampDUnAutreMarche(): void
    {
        $marche = $this->marche();
        $marche->close();
        $ailleurs = new Outcome($this->marche(), OutcomeDraft::joueur('Bob', Uuid::v7()), 0);

        $this->expectException(InvalidMarket::class);

        $marche->settle($ailleurs);
    }

    public function testUneAnnulationDitPourquoi(): void
    {
        $marche = $this->marche();
        $marche->void('Forfait de Bob');

        self::assertSame(MarketStatus::Voided, $marche->getStatus());
        self::assertSame('Forfait de Bob', $marche->getVoidReason());
        self::assertNotNull($marche->getVoidedAt());
    }

    public function testUneAnnulationSansMotifEstRefusee(): void
    {
        $this->expectException(InvalidMarket::class);

        $this->marche()->void('  ');
    }

    public function testUnMarcheAnnuleNeSeReglePlus(): void
    {
        $marche = $this->marche();
        $alice = new Outcome($marche, OutcomeDraft::joueur('Alice', Uuid::v7()), 0);
        $marche->void('Duel rejoué');

        $this->expectException(InvalidMarketTransition::class);

        $marche->settle($alice);
    }

    public function testLePlafondEstUnePartDeLaCagnotte(): void
    {
        $this->expectException(InvalidMarket::class);

        $this->marche(1.5);
    }

    public function testLesCampsSortentDansLOrdreDeLeurPosition(): void
    {
        $marche = $this->marche();
        $bob = new Outcome($marche, OutcomeDraft::joueur('Bob', Uuid::v7()), 1);
        $alice = new Outcome($marche, OutcomeDraft::joueur('Alice', Uuid::v7()), 0);

        self::assertSame([$alice, $bob], $marche->getOutcomes());
        self::assertTrue($marche->contient($alice));
    }

    private function marche(float $plafond = 0.20): Market
    {
        return new Market(
            new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable(), null, JoinCode::fromString('ABC234')),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            $plafond,
        );
    }
}
