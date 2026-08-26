<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\Relaxation;
use App\Module\Duels\Domain\SimulationReport;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissSimulation;
use App\Shared\Config\DuelsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les tests de propriété du §7 : on joue des éditions entières et on vérifie
 * qu'aucune contrainte n'est cassée en douce, sur cinquante seeds.
 *
 * L'édition de référence est celle de l'Olympiade : 24 joueurs, 5 tours, un
 * catalogue de 8 jeux à 2 terrains.
 */
final class SwissSimulationTest extends TestCase
{
    private const int SEEDS = 50;

    #[TestDox('Vingt-quatre joueurs, cinq tours, cinquante seeds : rien ne casse')]
    #[DataProvider('seeds')]
    public function testTwentyFourPlayersFiveRoundsFiftySeedsHoldTogether(int $seed): void
    {
        $report = self::simulate(24, 8, 2, 5, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertCount(5, $report->rounds);
        self::assertCount(60, $report->duels());
    }

    #[TestDox('L\'édition de référence tient sans relâcher aucune contrainte')]
    #[DataProvider('seeds')]
    public function testTheReferenceEditionHoldsWithoutRelaxingAnything(int $seed): void
    {
        $report = self::simulate(24, 8, 2, 5, $seed);

        self::assertSame([], $report->relaxationCounts());
        self::assertSame([], $report->warnings());
    }

    #[TestDox('Personne ne rencontre deux fois le même adversaire')]
    #[DataProvider('seeds')]
    public function testNobodyMeetsTheSameOpponentTwice(int $seed): void
    {
        $opponents = [];
        foreach (self::simulate(24, 8, 2, 5, $seed)->duels() as $duel) {
            $opponents[] = $duel->a < $duel->b ? $duel->a.'|'.$duel->b : $duel->b.'|'.$duel->a;
        }

        self::assertSame($opponents, \array_values(\array_unique($opponents)));
    }

    #[TestDox('Personne ne rejoue le même jeu')]
    #[DataProvider('seeds')]
    public function testNobodyPlaysTheSameGameTwice(int $seed): void
    {
        $played = [];
        foreach (self::simulate(24, 8, 2, 5, $seed)->duels() as $duel) {
            $played[] = $duel->a.'|'.$duel->gameId;
            $played[] = $duel->b.'|'.$duel->gameId;
        }

        self::assertSame($played, \array_values(\array_unique($played)));
    }

    #[TestDox('Un effectif impair distribue les byes sans jamais en donner deux')]
    #[DataProvider('seeds')]
    public function testAnOddFieldSpreadsByesWithoutEverGivingTwo(int $seed): void
    {
        $report = self::simulate(25, 8, 2, 5, $seed);
        $byes = $report->byes();

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertCount(5, $byes);
        self::assertCount(5, \array_unique($byes));
    }

    #[TestDox('Neuf joueurs sur six jeux à un terrain : tout écart est déclaré')]
    #[DataProvider('seeds')]
    public function testNinePlayersOverSixSingleTableGamesDeclareEveryDeviation(int $seed): void
    {
        // Six jeux à un seul terrain pour quatre duels par tour : le catalogue
        // est serré, l'appariement a le droit de relâcher — pas de le taire.
        $report = self::simulate(9, 6, 1, 5, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertSame(
            [] === $report->relaxationCounts(),
            [] === $report->warnings(),
            'Une contrainte relâchée sans avertissement, ou l\'inverse.',
        );
    }

    #[TestDox('Quarante joueurs sur dix jeux tiennent aussi les cinq tours')]
    #[DataProvider('seeds')]
    public function testFortyPlayersOverTenGamesAlsoHoldFiveRounds(int $seed): void
    {
        $report = self::simulate(40, 10, 2, 5, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertSame([], $report->relaxationCounts());
    }

    #[TestDox('Dès le deuxième tour, neuf duels sur dix opposent des voisins de rang')]
    public function testFromTheSecondRoundNineDuelsOutOfTenOpposeNeighboursInTheStandings(): void
    {
        $close = 0;
        $total = 0;

        foreach (self::seedValues() as $seed) {
            foreach (self::simulate(24, 8, 2, 5, $seed)->rounds as $round) {
                if (1 === $round->number) {
                    continue;
                }

                foreach ($round->pairing->duels as $duel) {
                    ++$total;
                    if ($round->rankDistance($duel) <= 3) {
                        ++$close;
                    }
                }
            }
        }

        self::assertGreaterThan(0, $total);
        self::assertGreaterThanOrEqual(0.9, $close / $total, \sprintf('%d duels serrés sur %d', $close, $total));
    }

    #[TestDox('Un catalogue de quatre jeux pour cinq tours relâche, et le déclare')]
    #[DataProvider('seeds')]
    public function testAFourGameCatalogueOverFiveRoundsRelaxesAndDeclaresIt(int $seed): void
    {
        $report = self::simulate(8, 4, 2, 5, $seed);

        // Cinq tours sur quatre jeux : au cinquième, tout le monde a tout joué.
        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertNotSame([], $report->relaxationCounts());
        self::assertNotSame([], $report->warnings());

        // C'est au dernier tour que le catalogue manque : il porte forcément
        // au moins un duel relâché, et son avertissement avec.
        self::assertNotSame([], $report->rounds[4]->pairing->warnings);
    }

    #[TestDox('Le jeu est relâché avant le rematch')]
    public function testTheGameIsRelaxedBeforeTheRematch(): void
    {
        $counts = self::simulate(8, 4, 2, 5, 1)->relaxationCounts();

        self::assertArrayHasKey(Relaxation::GamePlayedByBoth->value, $counts);
        self::assertArrayNotHasKey(Relaxation::Rematch->value, $counts);
    }

    #[TestDox('Le même seed rejoue exactement la même édition')]
    public function testTheSameSeedReplaysExactlyTheSameEdition(): void
    {
        self::assertEquals(self::simulate(24, 8, 2, 5, 99), self::simulate(24, 8, 2, 5, 99));
    }

    #[TestDox('Le classement final distribue tous les points des duels joués')]
    public function testTheFinalStandingsHandOutEveryPointOfThePlayedDuels(): void
    {
        $report = self::simulate(24, 8, 2, 5, 3);

        $awarded = \array_sum(\array_map(static fn (Standing $standing): int => $standing->points, $report->standings));

        // Chaque duel distribue 4 points (4+0 ou 3+1) ; sans bye, rien d'autre.
        self::assertSame(4 * \count($report->duels()), $awarded);
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach (self::seedValues() as $seed) {
            yield \sprintf('seed %d', $seed) => [$seed];
        }
    }

    /** @return list<int> */
    private static function seedValues(): array
    {
        return \range(1, self::SEEDS);
    }

    private static function simulate(int $players, int $games, int $tables, int $rounds, int $seed): SimulationReport
    {
        return SwissSimulation::run(
            \array_map(static fn (int $i): string => \sprintf('p%02d', $i), \range(1, $players)),
            \array_combine(
                \array_map(static fn (int $i): string => \sprintf('g%02d', $i), \range(1, $games)),
                \array_fill(0, $games, $tables),
            ),
            $rounds,
            $seed,
            new DuelsConfig($rounds, 2, ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0], -3),
        );
    }
}
