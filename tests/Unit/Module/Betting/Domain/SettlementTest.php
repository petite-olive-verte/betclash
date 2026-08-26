<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;
use App\Module\Betting\Domain\Odds;
use App\Module\Betting\Domain\PlacedBet;
use App\Module\Betting\Domain\Settlement;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le règlement d'un marché (doc/06-paris-et-cotes.md §4) : la cagnotte entière
 * revient aux parieurs du camp gagnant, au prorata, arrondie au jeton
 * supérieur — la maison absorbe les centimes, jamais le joueur.
 */
final class SettlementTest extends TestCase
{
    private const string ALICE = 'alice';
    private const string BOB = 'bob';

    #[TestDox('Le parieur du camp gagnant touche plus que sa mise')]
    public function testTheBettorOnTheWinningOutcomeGetsMoreThanTheirBet(): void
    {
        // L'exemple de référence, vu après la mise : Alice 65, Bob 35, Bob gagne.
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 10)],
        );

        // ceil(10 × 100 / 35) = ceil(28,57) = 29, soit +19 net.
        self::assertSame(['m1' => 29], $settlement->payouts);
    }

    #[TestDox('Le parieur du camp perdant ne touche pas un jeton')]
    public function testTheBettorOnTheLosingOutcomeGetsNotOneToken(): void
    {
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::ALICE,
            [new PlacedBet('m1', self::BOB, 10)],
        );

        self::assertSame([], $settlement->payouts);
        self::assertSame(0, $settlement->payoutFor('m1'));
        self::assertSame(['m1'], $settlement->losingBetIds);
    }

    #[TestDox('Une mise seule sur le camp gagnant récupère toute la cagnotte')]
    public function testALoneBetOnTheWinningOutcomeTakesTheWholePool(): void
    {
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 60, self::BOB => 40]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );

        self::assertSame(100, $settlement->payoutFor('m1'));
    }

    #[TestDox('La mise seule ne déborde jamais la cagnotte par un arrondi de flottant')]
    public function testTheLoneBetNeverOverflowsThePoolByAFloatRounding(): void
    {
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 22, self::BOB => 7]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 7)],
        );

        self::assertSame(29, $settlement->payoutFor('m1'));
        self::assertSame(0, $settlement->houseRounding());
    }

    #[TestDox('Deux mises égales touchent la même chose')]
    public function testTwoEqualBetsGetTheSame(): void
    {
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 30]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 15), new PlacedBet('m2', self::BOB, 15)],
        );

        self::assertSame($settlement->payoutFor('m1'), $settlement->payoutFor('m2'));
    }

    #[TestDox("Personne n'avait misé sur le camp gagnant")]
    public function testNobodyHadBetOnTheWinningOutcome(): void
    {
        // Seule l'amorce de la maison tenait ce camp : rien à verser.
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 5, self::BOB => 35]),
            self::ALICE,
            [new PlacedBet('m1', self::BOB, 30)],
        );

        self::assertSame([], $settlement->payouts);
        self::assertTrue($settlement->nobodyBelievedIt());
        self::assertSame(0, $settlement->houseRounding());
    }

    #[TestDox("La maison comble les jetons que l'arrondi fait manquer")]
    public function testTheHouseFillsTheTokensRoundingLeavesMissing(): void
    {
        // 3 mises de 10 sur un camp à 30, cagnotte 100 : ceil(10 × 100/30) = 34
        // chacune, soit 102 versés pour 100 en caisse.
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 70, self::BOB => 30]),
            self::BOB,
            [
                new PlacedBet('m1', self::BOB, 10),
                new PlacedBet('m2', self::BOB, 10),
                new PlacedBet('m3', self::BOB, 10),
            ],
        );

        self::assertSame(34, $settlement->payoutFor('m1'));
        self::assertSame(102, $settlement->totalPaid());
        self::assertSame(2, $settlement->houseRounding());
    }

    #[TestDox('Un arrondi juste ne coûte rien à la maison')]
    public function testAnExactRoundingCostsTheHouseNothing(): void
    {
        $settlement = Settlement::compute(
            Odds::fromPools([self::ALICE => 60, self::BOB => 40]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );

        self::assertSame(0, $settlement->houseRounding());
    }

    /**
     * Les propriétés d'arrondi de doc/06-paris-et-cotes.md §4, éprouvées sur
     * des cagnottes tirées au sort mais reproductibles.
     */
    #[TestDox("Les propriétés d'arrondi tiennent sur cent tirages")]
    public function testTheRoundingPropertiesHoldOverAHundredDraws(): void
    {
        \mt_srand(20261010);

        for ($draw = 0; $draw < 100; ++$draw) {
            $bets = [];
            $winners = \mt_rand(1, 6);

            for ($i = 0; $i < $winners; ++$i) {
                $bets[] = new PlacedBet('g'.$i, self::BOB, \mt_rand(1, 40));
            }

            $poolBob = \array_sum(\array_map(static fn (PlacedBet $m): int => $m->amount, $bets));
            $poolAlice = \mt_rand(1, 200);

            for ($i = 0; $i < \mt_rand(0, 4); ++$i) {
                $bets[] = new PlacedBet('p'.$i, self::ALICE, 1);
            }

            $odds = Odds::fromPools([self::ALICE => $poolAlice + 5, self::BOB => $poolBob]);
            $settlement = Settlement::compute($odds, self::BOB, $bets);

            $message = \sprintf('tirage %d : Alice %d, Bob %d', $draw, $poolAlice + 5, $poolBob);

            // Toute la cagnotte est versée, jamais moins…
            self::assertGreaterThanOrEqual($odds->total(), $settlement->totalPaid(), $message);
            // …et jamais plus d'un jeton d'arrondi par mise gagnante.
            self::assertLessThan($winners, $settlement->houseRounding(), $message);

            foreach ($bets as $bet) {
                if (self::BOB === $bet->outcomeId) {
                    // Une cote vaut au moins 1 : on ne perd jamais sur un camp gagnant.
                    self::assertGreaterThanOrEqual($bet->amount, $settlement->payoutFor($bet->id), $message);
                }
            }
        }
    }

    #[TestDox('Une mise sur un camp inconnu est refusée')]
    public function testABetOnAnUnknownOutcomeIsRejected(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', 'charlie', 10)],
        );
    }

    #[TestDox('Un camp gagnant inconnu est refusé')]
    public function testAnUnknownWinningOutcomeIsRejected(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(Odds::fromPools([self::ALICE => 65]), 'charlie', []);
    }

    #[TestDox('Deux mises ne peuvent pas porter le même identifiant')]
    public function testTwoBetsCannotCarryTheSameIdentifier(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 10), new PlacedBet('m1', self::BOB, 10)],
        );
    }

    #[TestDox('Une mise gagnante ne peut pas dépasser la cagnotte de son camp')]
    public function testAWinningBetCannotExceedItsOutcomesPool(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );
    }
}
