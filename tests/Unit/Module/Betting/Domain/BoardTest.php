<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Board;
use App\Module\Betting\Domain\Exception\InvalidOdds;
use App\Module\Betting\Domain\Odds;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le tableau du marché : les cotes traduites en tuiles (MVP-11, artboard
 * « Joueur · Marché ouvert »).
 *
 * Même exemple de référence que les cotes : Alice 65, Bob 25.
 */
final class BoardTest extends TestCase
{
    private const string ALICE = 'alice';
    private const string BOB = 'bob';

    private static function referenceExample(): Board
    {
        return Board::fromOdds(
            Odds::fromPools([self::ALICE => 65, self::BOB => 25]),
            [self::ALICE => 'Alice', self::BOB => 'Bob'],
        );
    }

    #[TestDox("Le tableau porte une ligne par camp, dans l'ordre du marché")]
    public function testTheBoardCarriesOneRowPerOutcomeInMarketOrder(): void
    {
        $board = self::referenceExample();

        self::assertCount(2, $board->rows);
        self::assertSame('Alice', $board->rows[0]->label);
        self::assertSame('Bob', $board->rows[1]->label);
    }

    #[TestDox('Une ligne porte la cagnotte, la cote et la part de son camp')]
    public function testARowCarriesThePoolTheOddsAndTheShareOfItsOutcome(): void
    {
        $alice = self::referenceExample()->row(self::ALICE);

        self::assertSame(65, $alice->pool);
        self::assertSame(1.38, \round($alice->decimal, 2));
        self::assertSame(0.72, \round($alice->share, 2));
    }

    #[TestDox('La cagnotte totale est celle du marché entier')]
    public function testTheTotalPoolIsThatOfTheWholeMarket(): void
    {
        self::assertSame(90, self::referenceExample()->total);
    }

    #[TestDox('La barre de répartition est la part en pour cent entiers')]
    public function testTheDistributionBarIsTheShareInWholePercent(): void
    {
        $board = self::referenceExample();

        self::assertSame(72, $board->row(self::ALICE)->percent());
        self::assertSame(28, $board->row(self::BOB)->percent());
    }

    #[TestDox("L'ordre des lignes ne suit pas les cotes : les tuiles ne bougent pas")]
    public function testTheRowOrderDoesNotFollowTheOddsSoTilesStayPut(): void
    {
        // Bob se charge et passe favori ; il reste la seconde tuile.
        $board = Board::fromOdds(
            Odds::fromPools([self::ALICE => 10, self::BOB => 90]),
            [self::ALICE => 'Alice', self::BOB => 'Bob'],
        );

        self::assertSame('Alice', $board->rows[0]->label);
        self::assertSame(90, $board->rows[1]->percent());
    }

    #[TestDox("Un camp que personne ne tient n'affiche pas de cote")]
    public function testAnOutcomeNobodyHoldsShowsNoOdds(): void
    {
        $board = Board::fromOdds(
            Odds::fromPools([self::ALICE => 40, self::BOB => 0]),
            [self::ALICE => 'Alice', self::BOB => 'Bob'],
        );

        self::assertFalse($board->row(self::BOB)->hasOdds());
        self::assertSame(0.0, $board->row(self::BOB)->decimal);
        self::assertTrue($board->row(self::ALICE)->hasOdds());
    }

    #[TestDox('Le tableau dit ce que rapporterait une mise déjà posée')]
    public function testTheBoardTellsWhatAnAlreadyPlacedStakeWouldPay(): void
    {
        // 10 sur Bob quand sa cagnotte en porte 25 sur 90 : ceil(10 × 90 / 25).
        self::assertSame(36, self::referenceExample()->payout(self::BOB, 10));
    }

    #[TestDox("Un marché sans camp n'a pas de tableau")]
    public function testAMarketWithoutOutcomesHasNoBoard(): void
    {
        $this->expectException(InvalidOdds::class);

        Board::fromOdds(Odds::fromPools([self::ALICE => 5]), []);
    }

    #[TestDox("On ne lit pas une ligne qui n'est pas au tableau")]
    public function testARowThatIsNotOnTheBoardIsNotRead(): void
    {
        $this->expectException(InvalidOdds::class);

        self::referenceExample()->row('karim');
    }
}
