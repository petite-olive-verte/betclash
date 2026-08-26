<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidSettlement;
use App\Module\Betting\Domain\Odds;
use App\Module\Betting\Domain\PlacedBet;
use App\Module\Betting\Domain\Settlement;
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

    public function testLeParieurDuCampGagnantTouchePlusQueSaMise(): void
    {
        // L'exemple de référence, vu après la mise : Alice 65, Bob 35, Bob gagne.
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 10)],
        );

        // ceil(10 × 100 / 35) = ceil(28,57) = 29, soit +19 net.
        self::assertSame(['m1' => 29], $reglement->payouts);
    }

    public function testLeParieurDuCampPerdantNeTouchePasUnJeton(): void
    {
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::ALICE,
            [new PlacedBet('m1', self::BOB, 10)],
        );

        self::assertSame([], $reglement->payouts);
        self::assertSame(0, $reglement->payoutFor('m1'));
        self::assertSame(['m1'], $reglement->losingBetIds);
    }

    public function testUneMiseSeuleSurLeCampGagnantRecupereToutLaCagnotte(): void
    {
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 60, self::BOB => 40]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );

        self::assertSame(100, $reglement->payoutFor('m1'));
    }

    public function testLaMiseSeuleNeDebordeJamaisLaCagnotteParUnArrondiDeFlottant(): void
    {
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 22, self::BOB => 7]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 7)],
        );

        self::assertSame(29, $reglement->payoutFor('m1'));
        self::assertSame(0, $reglement->houseRounding());
    }

    public function testDeuxMisesEgalesTouchentLaMemeChose(): void
    {
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 30]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 15), new PlacedBet('m2', self::BOB, 15)],
        );

        self::assertSame($reglement->payoutFor('m1'), $reglement->payoutFor('m2'));
    }

    public function testPersonneNAvaitMiseSurLeCampGagnant(): void
    {
        // Seule l'amorce de la maison tenait ce camp : rien à verser.
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 5, self::BOB => 35]),
            self::ALICE,
            [new PlacedBet('m1', self::BOB, 30)],
        );

        self::assertSame([], $reglement->payouts);
        self::assertTrue($reglement->nobodyBelievedIt());
        self::assertSame(0, $reglement->houseRounding());
    }

    public function testLaMaisonCombleLesJetonsQueLArrondiFaitManquer(): void
    {
        // 3 mises de 10 sur un camp à 30, cagnotte 100 : ceil(10 × 100/30) = 34
        // chacune, soit 102 versés pour 100 en caisse.
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 70, self::BOB => 30]),
            self::BOB,
            [
                new PlacedBet('m1', self::BOB, 10),
                new PlacedBet('m2', self::BOB, 10),
                new PlacedBet('m3', self::BOB, 10),
            ],
        );

        self::assertSame(34, $reglement->payoutFor('m1'));
        self::assertSame(102, $reglement->totalPaid());
        self::assertSame(2, $reglement->houseRounding());
    }

    public function testUnArrondiJusteNeCouteRienALaMaison(): void
    {
        $reglement = Settlement::compute(
            Odds::fromPools([self::ALICE => 60, self::BOB => 40]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );

        self::assertSame(0, $reglement->houseRounding());
    }

    /**
     * Les propriétés d'arrondi de doc/06-paris-et-cotes.md §4, éprouvées sur
     * des cagnottes tirées au sort mais reproductibles.
     */
    public function testLesProprietesDArrondiTiennentSurCentTirages(): void
    {
        \mt_srand(20261010);

        for ($tirage = 0; $tirage < 100; ++$tirage) {
            $mises = [];
            $gagnantes = \mt_rand(1, 6);

            for ($i = 0; $i < $gagnantes; ++$i) {
                $mises[] = new PlacedBet('g'.$i, self::BOB, \mt_rand(1, 40));
            }

            $cagnotteBob = \array_sum(\array_map(static fn (PlacedBet $m): int => $m->amount, $mises));
            $cagnotteAlice = \mt_rand(1, 200);

            for ($i = 0; $i < \mt_rand(0, 4); ++$i) {
                $mises[] = new PlacedBet('p'.$i, self::ALICE, 1);
            }

            $cotes = Odds::fromPools([self::ALICE => $cagnotteAlice + 5, self::BOB => $cagnotteBob]);
            $reglement = Settlement::compute($cotes, self::BOB, $mises);

            $message = \sprintf('tirage %d : Alice %d, Bob %d', $tirage, $cagnotteAlice + 5, $cagnotteBob);

            // Toute la cagnotte est versée, jamais moins…
            self::assertGreaterThanOrEqual($cotes->total(), $reglement->totalPaid(), $message);
            // …et jamais plus d'un jeton d'arrondi par mise gagnante.
            self::assertLessThan($gagnantes, $reglement->houseRounding(), $message);

            foreach ($mises as $mise) {
                if (self::BOB === $mise->outcomeId) {
                    // Une cote vaut au moins 1 : on ne perd jamais sur un camp gagnant.
                    self::assertGreaterThanOrEqual($mise->amount, $reglement->payoutFor($mise->id), $message);
                }
            }
        }
    }

    public function testUneMiseSurUnCampInconnuEstRefusee(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', 'charlie', 10)],
        );
    }

    public function testUnCampGagnantInconnuEstRefuse(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(Odds::fromPools([self::ALICE => 65]), 'charlie', []);
    }

    public function testDeuxMisesNePeuventPasPorterLeMemeIdentifiant(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 10), new PlacedBet('m1', self::BOB, 10)],
        );
    }

    public function testUneMiseGagnanteNePeutPasDepasserLaCagnotteDeSonCamp(): void
    {
        $this->expectException(InvalidSettlement::class);

        Settlement::compute(
            Odds::fromPools([self::ALICE => 65, self::BOB => 35]),
            self::BOB,
            [new PlacedBet('m1', self::BOB, 40)],
        );
    }
}
