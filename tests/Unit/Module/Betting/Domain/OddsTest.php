<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidOdds;
use App\Module\Betting\Domain\Odds;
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

    private static function exempleDeReference(): Odds
    {
        return Odds::fromPools([self::ALICE => 65, self::BOB => 25]);
    }

    public function testLaCagnotteTotaleEstLaSommeDesCamps(): void
    {
        self::assertSame(90, self::exempleDeReference()->total());
    }

    public function testLaCoteEstLaCagnotteTotaleDiviseeParCelleDuCamp(): void
    {
        $cotes = self::exempleDeReference();

        self::assertSame(1.38, \round($cotes->decimal(self::ALICE), 2));
        self::assertSame(3.6, \round($cotes->decimal(self::BOB), 2));
    }

    public function testLaPartEstCelleDuCampDansLaCagnotte(): void
    {
        $cotes = self::exempleDeReference();

        self::assertSame(0.72, \round($cotes->share(self::ALICE), 2));
        self::assertSame(0.28, \round($cotes->share(self::BOB), 2));
    }

    public function testLesPartsDeTousLesCampsFontUn(): void
    {
        $cotes = self::exempleDeReference();

        self::assertEqualsWithDelta(
            1.0,
            $cotes->share(self::ALICE) + $cotes->share(self::BOB),
            1.0E-9,
        );
    }

    public function testUneMiseChargeLeCampEtFaitBougerLesDeuxCotes(): void
    {
        $apres = self::exempleDeReference()->withStake(self::BOB, 10);

        self::assertSame(100, $apres->total());
        self::assertSame(1.54, \round($apres->decimal(self::ALICE), 2));
        self::assertSame(2.86, \round($apres->decimal(self::BOB), 2));
    }

    public function testLaMiseSimuleeNeTouchePasLesCotesDeDepart(): void
    {
        $avant = self::exempleDeReference();

        $avant->withStake(self::BOB, 10);

        self::assertSame(90, $avant->total());
    }

    public function testLeGainPotentielCompteLaMiseQuOnVaPoser(): void
    {
        // ceil(10 × 100 / 35) = ceil(28,57) = 29, soit +19 net.
        self::assertSame(29, self::exempleDeReference()->potentialPayout(self::BOB, 10));
    }

    public function testLeGainPotentielEstArrondiAuJetonSuperieur(): void
    {
        // ceil(10 × 75 / 75) = 10 : miser seul sur un camp vide rend la cagnotte.
        $cotes = Odds::fromPools([self::ALICE => 65, self::BOB => 0]);

        self::assertSame(75, $cotes->potentialPayout(self::BOB, 10));
    }

    public function testLArrondiNeGlissePasSurUnFlottant(): void
    {
        // 7 × (29 / 7) vaut 29,000000000000004 en flottant : arrondi au jeton
        // supérieur, la seule mise du camp toucherait 30 pour une cagnotte de 29.
        $cotes = Odds::fromPools([self::ALICE => 22, self::BOB => 7]);

        self::assertSame(29, $cotes->payout(self::BOB, 7));
    }

    public function testLeGainPotentielNEstJamaisInferieurALaMise(): void
    {
        $cotes = Odds::fromPools([self::ALICE => 1, self::BOB => 1_000]);

        self::assertGreaterThanOrEqual(50, $cotes->potentialPayout(self::BOB, 50));
    }

    public function testUneCoteVautAuMoinsUn(): void
    {
        $cotes = Odds::fromPools([self::ALICE => 999, self::BOB => 1]);

        self::assertGreaterThanOrEqual(1.0, $cotes->decimal(self::ALICE));
    }

    public function testUnCampSansUnJetonNAPasDeCote(): void
    {
        $cotes = Odds::fromPools([self::ALICE => 65, self::BOB => 0]);

        self::assertSame(0.0, $cotes->decimal(self::BOB));
        self::assertSame(0.0, $cotes->share(self::BOB));
    }

    public function testUnMarcheVideNAPasDeCote(): void
    {
        $cotes = Odds::fromPools([self::ALICE => 0, self::BOB => 0]);

        self::assertSame(0, $cotes->total());
        self::assertSame(0.0, $cotes->decimal(self::ALICE));
        self::assertSame(0.0, $cotes->share(self::ALICE));
    }

    public function testLaCagnotteDUnCampSeLit(): void
    {
        self::assertSame(25, self::exempleDeReference()->pool(self::BOB));
    }

    public function testLesCampsSeListentDansLOrdreDeLeurArrivee(): void
    {
        self::assertSame([self::ALICE, self::BOB], self::exempleDeReference()->outcomes());
    }

    public function testUnMarcheSansCampEstRefuse(): void
    {
        $this->expectException(InvalidOdds::class);

        Odds::fromPools([]);
    }

    public function testUneCagnotteNegativeEstRefusee(): void
    {
        $this->expectException(InvalidOdds::class);

        Odds::fromPools([self::ALICE => -1]);
    }

    public function testUnCampInconnuEstRefuse(): void
    {
        $this->expectException(InvalidOdds::class);

        self::exempleDeReference()->decimal('charlie');
    }

    public function testUneMiseNulleOuNegativeEstRefusee(): void
    {
        $this->expectException(InvalidOdds::class);

        self::exempleDeReference()->withStake(self::BOB, 0);
    }
}
