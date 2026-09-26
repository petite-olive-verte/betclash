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
 * L'édition de référence est celle de l'Olympiade : 24 joueurs et 8 tours, un
 * par jeu du catalogue (MVP-13b, #99).
 */
final class SwissSimulationTest extends TestCase
{
    private const int SEEDS = 50;

    #[TestDox('Vingt-quatre joueurs, huit tours, cinquante seeds : rien ne casse')]
    #[DataProvider('seeds')]
    public function testTwentyFourPlayersEightRoundsFiftySeedsHoldTogether(int $seed): void
    {
        $report = self::simulate(24, 8, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertCount(8, $report->rounds);
        self::assertCount(96, $report->duels());
    }

    #[TestDox('L\'édition de référence tient sans relâcher aucune contrainte')]
    #[DataProvider('seeds')]
    public function testTheReferenceEditionHoldsWithoutRelaxingAnything(int $seed): void
    {
        $report = self::simulate(24, 8, $seed);

        self::assertSame([], $report->relaxationCounts());
        self::assertSame([], $report->warnings());
    }

    #[TestDox('Personne ne rencontre deux fois le même adversaire')]
    #[DataProvider('seeds')]
    public function testNobodyMeetsTheSameOpponentTwice(int $seed): void
    {
        $opponents = [];
        foreach (self::simulate(24, 8, $seed)->duels() as $duel) {
            $opponents[] = $duel->a < $duel->b ? $duel->a.'|'.$duel->b : $duel->b.'|'.$duel->a;
        }

        self::assertSame($opponents, \array_values(\array_unique($opponents)));
    }

    #[TestDox('Un effectif impair distribue les byes sans jamais en donner deux')]
    #[DataProvider('seeds')]
    public function testAnOddFieldSpreadsByesWithoutEverGivingTwo(int $seed): void
    {
        $report = self::simulate(25, 8, $seed);
        $byes = $report->byes();

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertCount(8, $byes);
        self::assertCount(8, \array_unique($byes));
    }

    #[TestDox('Quarante joueurs tiennent aussi les huit tours')]
    #[DataProvider('seeds')]
    public function testFortyPlayersAlsoHoldEightRounds(int $seed): void
    {
        $report = self::simulate(40, 8, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertSame([], $report->relaxationCounts());
    }

    #[TestDox('Dès le deuxième tour, neuf duels sur dix opposent des voisins de rang')]
    public function testFromTheSecondRoundNineDuelsOutOfTenOpposeNeighboursInTheStandings(): void
    {
        $close = 0;
        $total = 0;

        foreach (self::seedValues() as $seed) {
            foreach (self::simulate(24, 8, $seed)->rounds as $round) {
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

    #[TestDox('Plus de tours que d\'adversaires : la revanche est relâchée, et déclarée')]
    #[DataProvider('seeds')]
    public function testMoreRoundsThanOpponentsRelaxesTheRematchAndDeclaresIt(int $seed): void
    {
        // Huit joueurs, huit tours : sept adversaires possibles chacun, donc
        // au huitième tour la revanche est inévitable.
        $report = self::simulate(8, 8, $seed);

        self::assertSame([], $report->violations, \implode("\n", $report->violations));
        self::assertArrayHasKey(Relaxation::Rematch->value, $report->relaxationCounts());
        self::assertNotSame([], $report->rounds[7]->pairing->warnings);

        // Une contrainte relâchée s'accompagne toujours de sa phrase, et
        // réciproquement : c'est le contrat du §4, et il ne dépend pas de ce
        // qu'on relâche.
        foreach ($report->rounds as $round) {
            self::assertSame(
                [] === $round->pairing->relaxationCounts(),
                [] === $round->pairing->warnings,
                'Une contrainte relâchée sans avertissement, ou l\'inverse.',
            );
        }
    }

    #[TestDox('Le même seed rejoue exactement la même édition')]
    public function testTheSameSeedReplaysExactlyTheSameEdition(): void
    {
        self::assertEquals(self::simulate(24, 8, 99), self::simulate(24, 8, 99));
    }

    #[TestDox('Le classement final distribue tous les points des duels joués')]
    public function testTheFinalStandingsHandOutEveryPointOfThePlayedDuels(): void
    {
        $report = self::simulate(24, 8, 3);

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

    private static function simulate(int $players, int $rounds, int $seed): SimulationReport
    {
        return SwissSimulation::run(
            \array_map(static fn (int $i): string => \sprintf('p%02d', $i), \range(1, $players)),
            $rounds,
            $seed,
            new DuelsConfig(2, ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0], -3),
        );
    }
}
