<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\TeamSpread;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * « Répartir au hasard » (#295) : les joueurs sans équipe vont, au hasard,
 * dans les équipes les plus petites, jusqu'à des effectifs à un joueur près.
 *
 * Aucune base : des effectifs et des joueurs entrent, une place par joueur
 * sort. Le hasard est semé, pour rejouer chaque cas tel quel.
 */
final class TeamSpreadTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 7, 42, 2026] as $seed) {
            yield 'graine '.$seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    #[TestDox('Sept joueurs dans trois équipes de deux : tous placés, et les effectifs ne diffèrent que d\'un joueur')]
    public function testEveryoneIsPlacedAndSizesDifferByOneAtMost(int $seed): void
    {
        $players = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7'];

        $placed = TeamSpread::of(['lutins' => 2, 'rennes' => 2, 'etoiles' => 2], $players, new Randomizer(new Mt19937($seed)));

        $keys = \array_keys($placed);
        \sort($keys);
        self::assertSame($players, $keys);

        $sizes = $this->sizes(['lutins' => 2, 'rennes' => 2, 'etoiles' => 2], $placed);
        \sort($sizes);
        self::assertSame([4, 4, 5], $sizes);
    }

    #[DataProvider('seeds')]
    #[TestDox('Les plus petites équipes se remplissent d\'abord : la plus grande ne reçoit personne')]
    public function testTheSmallestTeamsFillFirst(int $seed): void
    {
        $placed = TeamSpread::of(['lutins' => 3, 'rennes' => 0, 'etoiles' => 1], ['p1', 'p2', 'p3', 'p4'], new Randomizer(new Mt19937($seed)));

        $sizes = $this->sizes(['lutins' => 3, 'rennes' => 0, 'etoiles' => 1], $placed);
        self::assertSame(3, $sizes['lutins']);
        \sort($sizes);
        self::assertSame([2, 3, 3], $sizes);
    }

    #[TestDox('Le hasard décide qui va où : deux tirages ne rendent pas la même répartition')]
    public function testChanceDecidesWhoGoesWhere(): void
    {
        $players = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8'];
        $sizes = ['lutins' => 0, 'rennes' => 0, 'etoiles' => 0, 'sapins' => 0];

        $draws = [];

        foreach ([1, 2, 3, 4, 5] as $seed) {
            $placed = TeamSpread::of($sizes, $players, new Randomizer(new Mt19937($seed)));
            \ksort($placed);
            $draws[\serialize($placed)] = true;
        }

        self::assertGreaterThan(1, \count($draws));
    }

    #[TestDox('Aucune équipe : personne n\'est placé')]
    public function testNoTeamPlacesNobody(): void
    {
        self::assertSame([], TeamSpread::of([], ['p1', 'p2'], new Randomizer(new Mt19937(1))));
    }

    #[TestDox('Personne à placer : rien ne bouge')]
    public function testNobodyToPlaceMovesNothing(): void
    {
        self::assertSame([], TeamSpread::of(['lutins' => 2], [], new Randomizer(new Mt19937(1))));
    }

    /**
     * @param array<string, int>    $before
     * @param array<string, string> $placed
     *
     * @return array<string, int>
     */
    private function sizes(array $before, array $placed): array
    {
        foreach ($placed as $team) {
            ++$before[$team];
        }

        return $before;
    }
}
