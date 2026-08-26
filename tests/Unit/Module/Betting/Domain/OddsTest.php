<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidOdds;
use App\Module\Betting\Domain\Odds;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les cotes du pari mutuel (doc/06-paris-et-cotes.md §3). Personne ne les
 * fixe : elles tombent de la cagnotte, et elles bougent à chaque mise.
 *
 * L'exemple de référence est celui de la page évènement : Alice 65 (dont 5
 * d'amorce), Bob 25 (dont 5 d'amorce), je mise 10 sur Bob.
 */
final class OddsTest extends TestCase
{
    private const string ALICE = 'alice';
    private const string BOB = 'bob';

    private static function referenceExample(): Odds
    {
        return Odds::fromPools([self::ALICE => 65, self::BOB => 25]);
    }

    #[TestDox('La cagnotte totale est la somme des camps')]
    public function testTheTotalPoolIsTheSumOfTheOutcomes(): void
    {
        self::assertSame(90, self::referenceExample()->total());
    }

    #[TestDox('La cote est la cagnotte totale divisée par celle du camp')]
    public function testTheOddsAreTheTotalPoolDividedByTheOutcomes(): void
    {
        $odds = self::referenceExample();

        self::assertSame(1.38, \round($odds->decimal(self::ALICE), 2));
        self::assertSame(3.6, \round($odds->decimal(self::BOB), 2));
    }

    #[TestDox('La part est celle du camp dans la cagnotte')]
    public function testTheShareIsTheOutcomesShareOfThePool(): void
    {
        $odds = self::referenceExample();

        self::assertSame(0.72, \round($odds->share(self::ALICE), 2));
        self::assertSame(0.28, \round($odds->share(self::BOB), 2));
    }

    #[TestDox('Les parts de tous les camps font un')]
    public function testTheSharesOfAllOutcomesSumToOne(): void
    {
        $odds = self::referenceExample();

        self::assertEqualsWithDelta(
            1.0,
            $odds->share(self::ALICE) + $odds->share(self::BOB),
            1.0E-9,
        );
    }

    #[TestDox('Une mise charge le camp et fait bouger les deux cotes')]
    public function testABetLoadsTheOutcomeAndMovesBothOdds(): void
    {
        $after = self::referenceExample()->withStake(self::BOB, 10);

        self::assertSame(100, $after->total());
        self::assertSame(1.54, \round($after->decimal(self::ALICE), 2));
        self::assertSame(2.86, \round($after->decimal(self::BOB), 2));
    }

    #[TestDox('La mise simulée ne touche pas les cotes de départ')]
    public function testTheSimulatedBetDoesNotTouchTheStartingOdds(): void
    {
        $before = self::referenceExample();

        $before->withStake(self::BOB, 10);

        self::assertSame(90, $before->total());
    }

    #[TestDox("Le gain potentiel compte la mise qu'on va poser")]
    public function testThePotentialPayoutCountsTheBetAboutToBePlaced(): void
    {
        // ceil(10 × 100 / 35) = ceil(28,57) = 29, soit +19 net.
        self::assertSame(29, self::referenceExample()->potentialPayout(self::BOB, 10));
    }

    #[TestDox('Le gain potentiel est arrondi au jeton supérieur')]
    public function testThePotentialPayoutIsRoundedUpToTheToken(): void
    {
        // ceil(10 × 75 / 75) = 10 : miser seul sur un camp vide rend la cagnotte.
        $odds = Odds::fromPools([self::ALICE => 65, self::BOB => 0]);

        self::assertSame(75, $odds->potentialPayout(self::BOB, 10));
    }

    #[TestDox("L'arrondi ne glisse pas sur un flottant")]
    public function testRoundingDoesNotDriftOnAFloat(): void
    {
        // 7 × (29 / 7) vaut 29,000000000000004 en flottant : arrondi au jeton
        // supérieur, la seule mise du camp toucherait 30 pour une cagnotte de 29.
        $odds = Odds::fromPools([self::ALICE => 22, self::BOB => 7]);

        self::assertSame(29, $odds->payout(self::BOB, 7));
    }

    #[TestDox("Le gain potentiel n'est jamais inférieur à la mise")]
    public function testThePotentialPayoutIsNeverLowerThanTheBet(): void
    {
        $odds = Odds::fromPools([self::ALICE => 1, self::BOB => 1_000]);

        self::assertGreaterThanOrEqual(50, $odds->potentialPayout(self::BOB, 50));
    }

    #[TestDox('Une cote vaut au moins un')]
    public function testOddsAreWorthAtLeastOne(): void
    {
        $odds = Odds::fromPools([self::ALICE => 999, self::BOB => 1]);

        self::assertGreaterThanOrEqual(1.0, $odds->decimal(self::ALICE));
    }

    #[TestDox("Un camp sans un jeton n'a pas de cote")]
    public function testAnOutcomeWithoutATokenHasNoOdds(): void
    {
        $odds = Odds::fromPools([self::ALICE => 65, self::BOB => 0]);

        self::assertSame(0.0, $odds->decimal(self::BOB));
        self::assertSame(0.0, $odds->share(self::BOB));
    }

    #[TestDox("Un marché vide n'a pas de cote")]
    public function testAnEmptyMarketHasNoOdds(): void
    {
        $odds = Odds::fromPools([self::ALICE => 0, self::BOB => 0]);

        self::assertSame(0, $odds->total());
        self::assertSame(0.0, $odds->decimal(self::ALICE));
        self::assertSame(0.0, $odds->share(self::ALICE));
    }

    #[TestDox("La cagnotte d'un camp se lit")]
    public function testAnOutcomesPoolCanBeRead(): void
    {
        self::assertSame(25, self::referenceExample()->pool(self::BOB));
    }

    #[TestDox("Les camps se listent dans l'ordre de leur arrivée")]
    public function testOutcomesAreListedInArrivalOrder(): void
    {
        self::assertSame([self::ALICE, self::BOB], self::referenceExample()->outcomes());
    }

    #[TestDox('Un marché sans camp est refusé')]
    public function testAMarketWithoutAnOutcomeIsRejected(): void
    {
        $this->expectException(InvalidOdds::class);

        Odds::fromPools([]);
    }

    #[TestDox('Une cagnotte négative est refusée')]
    public function testANegativePoolIsRejected(): void
    {
        $this->expectException(InvalidOdds::class);

        Odds::fromPools([self::ALICE => -1]);
    }

    #[TestDox('Un camp inconnu est refusé')]
    public function testAnUnknownOutcomeIsRejected(): void
    {
        $this->expectException(InvalidOdds::class);

        self::referenceExample()->decimal('charlie');
    }

    #[TestDox('Une mise nulle ou négative est refusée')]
    public function testAZeroOrNegativeBetIsRejected(): void
    {
        $this->expectException(InvalidOdds::class);

        self::referenceExample()->withStake(self::BOB, 0);
    }
}
