<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\RoundRobin;
use App\Module\Teams\Domain\TeamPairing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le round robin du dimanche, calculé sans base (MVP-21).
 *
 * doc/03-flow-partie.md §6 ne demande pas seulement « chaque équipe affronte
 * toutes les autres » : il impose la **méthode du cercle**, « pour que chaque
 * équipe joue à intervalles réguliers ». C'est cette seconde moitié de la
 * phrase qu'on vérifie ici, parce que c'est celle qu'un produit croisé naïf
 * trahit — il ferait enchaîner trois matchs à la première équipe pendant que
 * la dernière attend son tour.
 *
 * Les matchs sortent **à plat**, dans leur ordre de passage : il ne s'en joue
 * qu'un à la fois, et c'est ce qui laisse le public parier (la rotation
 * `public = toutes les équipes − {a, b}` du même §6 n'a pas d'autre sens).
 */
final class RoundRobinTest extends TestCase
{
    #[TestDox('Quatre équipes se rencontrent en six matchs, dans l\'ordre du cercle')]
    public function testFourTeamsMeetInSixMatchesInCircleOrder(): void
    {
        // La méthode du cercle, déroulée à la main sur [A, B, C, D] : on fige
        // A, on apparie les extrémités vers le centre, puis on fait tourner
        // les trois autres d'un cran. Trois tours de deux matchs.
        self::assertSame(
            [['A', 'D'], ['B', 'C'], ['A', 'C'], ['D', 'B'], ['A', 'B'], ['C', 'D']],
            self::pairs(RoundRobin::of(['A', 'B', 'C', 'D'])),
        );
    }

    #[TestDox('Aucune équipe ne joue trois matchs de suite, ce que l\'ordre naïf ferait')]
    public function testNoTeamPlaysThreeMatchesInARow(): void
    {
        $matches = RoundRobin::of(['A', 'B', 'C', 'D', 'E', 'F']);

        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $team) {
            self::assertLessThanOrEqual(
                2,
                self::longestRun($matches, $team),
                \sprintf('L\'équipe %s enchaîne trop de matchs sans souffler.', $team),
            );
        }
    }

    #[TestDox('Chaque paire d\'équipes se rencontre une fois et une seule')]
    public function testEveryPairMeetsExactlyOnce(): void
    {
        $matches = RoundRobin::of(['A', 'B', 'C', 'D', 'E']);

        $met = \array_map(
            static function (TeamPairing $match): string {
                $pair = [$match->a, $match->b];
                \sort($pair);

                return \implode('–', $pair);
            },
            $matches,
        );

        self::assertCount(10, $met);
        self::assertSame($met, \array_values(\array_unique($met)));
    }

    #[TestDox('Les matchs sont numérotés dans leur ordre de passage, à partir de 1')]
    public function testMatchesAreNumberedInPlayingOrder(): void
    {
        $matches = RoundRobin::of(['A', 'B', 'C', 'D']);

        self::assertSame(
            [1, 2, 3, 4, 5, 6],
            \array_map(static fn (TeamPairing $match): int => $match->number, $matches),
        );
    }

    #[TestDox('Un effectif impair fait reposer une équipe à chaque tour')]
    public function testAnOddNumberOfTeamsRestsOneTeamEachRound(): void
    {
        // Trois équipes : le cercle en compte quatre avec la fantôme, et
        // chaque tour ne pose donc qu'un match au lieu de deux.
        self::assertSame(
            [['B', 'C'], ['A', 'C'], ['A', 'B']],
            self::pairs(RoundRobin::of(['A', 'B', 'C'])),
        );
    }

    #[TestDox('Deux équipes ne se rencontrent qu\'une fois : un seul match')]
    public function testTwoTeamsPlayASingleMatch(): void
    {
        self::assertSame([['A', 'B']], self::pairs(RoundRobin::of(['A', 'B'])));
    }

    #[TestDox('Moins de deux équipes ne fait aucun match')]
    public function testFewerThanTwoTeamsMakeNoMatch(): void
    {
        self::assertSame([], RoundRobin::of(['A']));
        self::assertSame([], RoundRobin::of([]));
    }

    #[TestDox('Le nombre de matchs s\'annonce avant que les équipes existent')]
    public function testTheNumberOfMatchesIsAnnouncedBeforeTheTeamsExist(): void
    {
        // Le desk le montre au commissaire avant la pose, pour qu'il sache ce
        // que sa taille d'équipe coûte en temps de dimanche (#137).
        self::assertSame(0, RoundRobin::matchCount(1));
        self::assertSame(1, RoundRobin::matchCount(2));
        self::assertSame(6, RoundRobin::matchCount(4));
        self::assertSame(15, RoundRobin::matchCount(6));
        self::assertSame(66, RoundRobin::matchCount(12));
    }

    /**
     * @param list<TeamPairing> $matches
     *
     * @return list<array{string, string}>
     */
    private static function pairs(array $matches): array
    {
        return \array_map(
            static fn (TeamPairing $match): array => [$match->a, $match->b],
            $matches,
        );
    }

    /**
     * La plus longue série de matchs consécutifs où cette équipe est engagée.
     *
     * @param list<TeamPairing> $matches
     */
    private static function longestRun(array $matches, string $team): int
    {
        $longest = 0;
        $current = 0;

        foreach ($matches as $match) {
            $current = $match->opposes($team) ? $current + 1 : 0;
            $longest = \max($longest, $current);
        }

        return $longest;
    }
}
