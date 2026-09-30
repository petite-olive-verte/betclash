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
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les invariants d'un marché, refusés dès l'entité : un marché ne saute pas
 * d'état, ne se règle pas sur un camp étranger, et ne s'annule pas sans motif
 * (doc/06-paris-et-cotes.md §2, doc/01-architecture.md §3.3).
 */
final class MarketTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Un marché naît ouvert')]
    public function testAMarketIsBornOpen(): void
    {
        $market = $this->market();

        self::assertSame(MarketStatus::Open, $market->getStatus());
        self::assertTrue($market->acceptsBets());
        self::assertNull($market->getClosedAt());
    }

    #[TestDox('La première manche ferme le marché')]
    public function testTheFirstLegClosesTheMarket(): void
    {
        $market = $this->market();
        $market->close();

        self::assertSame(MarketStatus::Closed, $market->getStatus());
        self::assertNotNull($market->getClosedAt());
        self::assertFalse($market->acceptsBets());
    }

    #[TestDox('Un guichet ouvert admet une mise posée à toute heure')]
    public function testAnOpenCounterAdmitsABetPlacedAtAnyTime(): void
    {
        $market = $this->market();

        self::assertTrue($market->admits(new \DateTimeImmutable('2026-10-10 14:00:00')));
        self::assertTrue($market->admits(new \DateTimeImmutable('2999-01-01 00:00:00')));
    }

    #[TestDox("Un guichet fermé admet ce qui est arrivé jusqu'à sa fermeture, pas après")]
    public function testAClosedCounterAdmitsWhatCameUpToItsClosingAndNoLater(): void
    {
        $market = $this->market();
        $market->close();

        $closedAt = $market->getClosedAt();

        self::assertNotNull($closedAt);
        self::assertTrue($market->admits($closedAt->modify('-1 second')));

        // La frontière penche du côté qui ne dépossède personne : les deux
        // horodatages sont écrits à la seconde, et rembourser une mise honnête
        // de la même seconde serait une injustice visible.
        self::assertTrue($market->admits($closedAt));
        self::assertFalse($market->admits($closedAt->modify('+1 second')));
    }

    #[TestDox('Un marché déjà fermé ne se referme pas')]
    public function testAnAlreadyClosedMarketDoesNotCloseAgain(): void
    {
        $market = $this->market();
        $market->close();

        $this->expectException(InvalidMarketTransition::class);

        $market->close();
    }

    #[TestDox("Un marché ouvert ne se règle qu'une fois fermé")]
    public function testAnOpenMarketOnlySettlesOnceClosed(): void
    {
        $market = $this->market();
        $alice = new Outcome($market, OutcomeDraft::player('Alice', Uuid::v7()), 0);

        $this->expectException(InvalidMarketTransition::class);

        $market->settle($alice);
    }

    #[TestDox('Le règlement fige le camp gagnant')]
    public function testSettlementFreezesTheWinningOutcome(): void
    {
        $market = $this->market();
        $alice = new Outcome($market, OutcomeDraft::player('Alice', Uuid::v7()), 0);
        $market->close();
        $market->settle($alice);

        self::assertSame(MarketStatus::Settled, $market->getStatus());
        self::assertSame($alice, $market->getWinningOutcome());
        self::assertNotNull($market->getSettledAt());
    }

    #[TestDox("Un marché ne se règle pas sur le camp d'un autre marché")]
    public function testAMarketDoesNotSettleOnAnotherMarketsOutcome(): void
    {
        $market = $this->market();
        $market->close();
        $elsewhere = new Outcome($this->market(), OutcomeDraft::player('Bob', Uuid::v7()), 0);

        $this->expectException(InvalidMarket::class);

        $market->settle($elsewhere);
    }

    #[TestDox('Une annulation dit pourquoi')]
    public function testAVoidSaysWhy(): void
    {
        $market = $this->market();
        $market->void('Forfait de Bob');

        self::assertSame(MarketStatus::Voided, $market->getStatus());
        self::assertSame('Forfait de Bob', $market->getVoidReason());
        self::assertNotNull($market->getVoidedAt());
    }

    #[TestDox('Une annulation sans motif est refusée')]
    public function testAVoidWithoutAReasonIsRejected(): void
    {
        $this->expectException(InvalidMarket::class);

        $this->market()->void('  ');
    }

    #[TestDox('Un marché annulé ne se règle plus')]
    public function testAVoidedMarketNoLongerSettles(): void
    {
        $market = $this->market();
        $alice = new Outcome($market, OutcomeDraft::player('Alice', Uuid::v7()), 0);
        $market->void('Duel rejoué');

        $this->expectException(InvalidMarketTransition::class);

        $market->settle($alice);
    }

    #[TestDox('Le plafond est une part de la cagnotte')]
    public function testTheCapIsAShareOfThePool(): void
    {
        $this->expectException(InvalidMarket::class);

        $this->market(1.5);
    }

    #[TestDox("Les camps sortent dans l'ordre de leur position")]
    public function testOutcomesComeOutInPositionOrder(): void
    {
        $market = $this->market();
        $bob = new Outcome($market, OutcomeDraft::player('Bob', Uuid::v7()), 1);
        $alice = new Outcome($market, OutcomeDraft::player('Alice', Uuid::v7()), 0);

        self::assertSame([$alice, $bob], $market->getOutcomes());
        self::assertTrue($market->contains($alice));
    }

    private function market(float $cap = 0.20): Market
    {
        return new Market(
            new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable(), null, JoinCode::fromString('ABC234'), self::theEditionRules()),
            SubjectType::Duel,
            Uuid::v7(),
            MarketKind::Winner,
            $cap,
        );
    }
}
