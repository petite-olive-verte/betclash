<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\RoundRobin;
use App\Module\Teams\Domain\TeamPairing;
use App\Module\Teams\Domain\TeamRoundPairing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * La rotation des équipes du dimanche, calculée sans base (MVP-21, #148).
 *
 * doc/03-flow-partie.md §6 ne demande pas seulement « chaque équipe affronte
 * toutes les autres » : il impose la **méthode du cercle**, « pour que chaque
 * équipe joue à intervalles réguliers ». C'est cette seconde moitié de la
 * phrase qu'on vérifie ici, parce que c'est celle qu'un produit croisé naïf
 * trahit — il ferait enchaîner trois matchs à la première équipe pendant que
 * la dernière attend son tour.
 *
 * Le cercle sort **tour par tour** depuis #148 : un jeu d'équipe donne un
 * tour, où chaque équipe joue une fois, et le desk en publie un à la fois.
 */
final class RoundRobinTest extends TestCase
{
    #[TestDox('Quatre équipes se rencontrent en trois tours de deux matchs, dans l\'ordre du cercle')]
    public function testFourTeamsMeetInThreeRoundsOfTwoMatchesInCircleOrder(): void
    {
        // La méthode du cercle, déroulée à la main sur [A, B, C, D] : on fige
        // A, on apparie les extrémités vers le centre, puis on fait tourner
        // les trois autres d'un cran.
        self::assertSame(
            [
                [['A', 'D'], ['B', 'C']],
                [['A', 'C'], ['D', 'B']],
                [['A', 'B'], ['C', 'D']],
            ],
            self::roundsOf(RoundRobin::of(['A', 'B', 'C', 'D'])),
        );
    }

    #[TestDox('Aucune équipe ne joue trois matchs de suite, ce que l\'ordre naïf ferait')]
    public function testNoTeamPlaysThreeMatchesInARow(): void
    {
        $matches = self::flat(RoundRobin::of(['A', 'B', 'C', 'D', 'E', 'F']));

        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $team) {
            self::assertLessThanOrEqual(
                2,
                self::longestRun($matches, $team),
                \sprintf('L\'équipe %s enchaîne trop de matchs sans souffler.', $team),
            );
        }
    }

    #[TestDox('Chaque paire d\'équipes se rencontre une fois et une seule, et chaque équipe joue une fois par tour')]
    public function testEveryPairMeetsExactlyOnceAndEveryTeamPlaysOncePerRound(): void
    {
        $rounds = RoundRobin::of(['A', 'B', 'C', 'D', 'E']);

        $met = \array_map(
            static function (TeamPairing $match): string {
                $pair = [$match->a, $match->b];
                \sort($pair);

                return \implode('–', $pair);
            },
            self::flat($rounds),
        );

        self::assertCount(10, $met);
        self::assertSame($met, \array_values(\array_unique($met)));

        foreach ($rounds as $round) {
            $playing = [];

            foreach ($round->matches as $match) {
                $playing[] = $match->a;
                $playing[] = $match->b;
            }

            // Cinq équipes : quatre jouent, la cinquième se repose.
            self::assertNotNull($round->resting);
            $playing[] = $round->resting;
            \sort($playing);
            self::assertSame(['A', 'B', 'C', 'D', 'E'], $playing);
        }
    }

    #[TestDox('Les matchs d\'un tour sont numérotés dans leur ordre de passage, à partir de 1')]
    public function testTheMatchesOfARoundAreNumberedInPlayingOrder(): void
    {
        foreach (RoundRobin::of(['A', 'B', 'C', 'D']) as $round) {
            self::assertSame(
                [1, 2],
                \array_map(static fn (TeamPairing $match): int => $match->number, $round->matches),
            );
        }
    }

    #[TestDox('Un effectif impair fait reposer une équipe à chaque tour')]
    public function testAnOddNumberOfTeamsRestsOneTeamEachRound(): void
    {
        // Trois équipes : le cercle en compte quatre avec la fantôme, et
        // chaque tour ne pose donc qu'un match au lieu de deux.
        self::assertSame(
            [[['B', 'C']], [['A', 'C']], [['A', 'B']]],
            self::roundsOf(RoundRobin::of(['A', 'B', 'C'])),
        );
    }

    #[TestDox('Deux équipes ne se rencontrent qu\'une fois : un tour, un match')]
    public function testTwoTeamsPlayASingleMatch(): void
    {
        self::assertSame([[['A', 'B']]], self::roundsOf(RoundRobin::of(['A', 'B'])));
    }

    #[TestDox('Moins de deux équipes ne fait aucun tour')]
    public function testFewerThanTwoTeamsMakeNoRound(): void
    {
        self::assertSame([], RoundRobin::of(['A']));
        self::assertSame([], RoundRobin::of([]));
    }

    #[TestDox('Le tour que le desk publie se tire du cercle à son rang')]
    public function testTheRoundTheDeskPublishesIsTakenFromTheCircleAtItsRank(): void
    {
        // Le deuxième tour du cercle déroulé plus haut sur [A, B, C, D]. Le
        // rang est le nombre de tours d'équipes déjà publiés (#148).
        $round = RoundRobin::round(['A', 'B', 'C', 'D'], 1);

        self::assertSame([['A', 'C'], ['D', 'B']], self::pairs($round->matches));
        self::assertNull($round->resting);
    }

    #[TestDox('À nombre impair, une équipe se repose, et le repos tourne d\'un jeu au suivant')]
    public function testWithAnOddNumberOfTeamsOneRestsAndTheRestTurnsFromGameToGame(): void
    {
        // Le cercle de [A, B, C] compte quatre places avec la place vide. On
        // fige A, les autres tournent : la place vide fait face à A, puis à
        // B, puis à C. Il n'y a pas d'équipe joker (ADR-029).
        $rounds = \array_map(
            static fn (int $index): TeamRoundPairing => RoundRobin::round(['A', 'B', 'C'], $index),
            [0, 1, 2],
        );

        self::assertSame(['A', 'B', 'C'], \array_map(static fn (TeamRoundPairing $round): ?string => $round->resting, $rounds));
        self::assertSame(
            [[['B', 'C']], [['A', 'C']], [['A', 'B']]],
            \array_map(static fn (TeamRoundPairing $round): array => self::pairs($round->matches), $rounds),
        );
    }

    #[TestDox('Les matchs d\'un tour sont numérotés de 1 à n, sans trou pour l\'équipe au repos')]
    public function testTheMatchesOfARoundAreNumberedWithoutAGapForTheRestingTeam(): void
    {
        // Cinq équipes : le cercle de [A, B, C, D, E] et sa place vide apparie
        // A à la place vide, B à E, C à D. Deux matchs, numérotés 1 et 2.
        $round = RoundRobin::round(['A', 'B', 'C', 'D', 'E'], 0);

        self::assertSame('A', $round->resting);
        self::assertSame([['B', 'E'], ['C', 'D']], self::pairs($round->matches));
        self::assertSame([1, 2], \array_map(static fn (TeamPairing $match): int => $match->number, $round->matches));
    }

    #[TestDox('Le catalogue plus long que le cercle : la rotation boucle, et reprend au début')]
    public function testWhenTheCatalogueOutlastsTheCircleTheRotationLoops(): void
    {
        // Quatre équipes font un cercle de trois tours. Le quatrième jeu
        // rejoue le premier tour, [A, D] puis [B, C].
        self::assertSame(
            [['A', 'D'], ['B', 'C']],
            self::pairs(RoundRobin::round(['A', 'B', 'C', 'D'], 3)->matches),
        );
    }

    #[TestDox('Deux équipes qui se sont déjà rencontrées reviennent déclarées, jamais en silence')]
    public function testTwoTeamsThatAlreadyMetComeBackDeclared(): void
    {
        // A et C se sont rencontrées, B et D jamais. Le tour de rang 1 oppose
        // [A, C] puis [D, B] : le premier match porte sa revanche, le second
        // non, et le commissaire lit la phrase avant de publier.
        $round = RoundRobin::round(['A', 'B', 'C', 'D'], 1, ['A' => ['C'], 'C' => ['A']]);

        self::assertSame(['rematch'], $round->matches[0]->relaxations);
        self::assertSame([], $round->matches[1]->relaxations);
        self::assertSame(['1 match entre équipes qui se sont déjà rencontrées'], $round->warnings);
    }

    #[TestDox('Un tour sans revanche n\'a rien à signaler')]
    public function testARoundWithoutARematchHasNothingToReport(): void
    {
        $round = RoundRobin::round(['A', 'B', 'C', 'D'], 0, ['A' => ['C'], 'C' => ['A']]);

        self::assertSame([], $round->warnings);
    }

    #[TestDox('Deux revanches dans le même tour s\'accordent au pluriel')]
    public function testTwoRematchesInTheSameRoundAreWrittenInThePlural(): void
    {
        $round = RoundRobin::round(
            ['A', 'B', 'C', 'D'],
            3,
            ['A' => ['D'], 'D' => ['A'], 'B' => ['C'], 'C' => ['B']],
        );

        self::assertSame(['2 matchs entre équipes qui se sont déjà rencontrées'], $round->warnings);
    }

    #[TestDox('Un rang négatif est refusé')]
    public function testANegativeRankIsRefused(): void
    {
        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('avant le premier');

        RoundRobin::round(['A', 'B'], -1);
    }

    #[TestDox('Moins de deux équipes : le tour est refusé plutôt que bouclé')]
    public function testFewerThanTwoTeamsAreRefusedRatherThanWrapped(): void
    {
        // Sous deux équipes, le cercle est vide : il n'y a pas de tour où
        // boucler, et le refus vaut mieux qu'une division par zéro.
        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('au moins deux équipes');

        RoundRobin::round(['A'], 0);
    }

    #[TestDox('Une équipe nommée deux fois est refusée')]
    public function testATeamNamedTwiceIsRefused(): void
    {
        $this->expectException(InvalidTeamRound::class);
        $this->expectExceptionMessage('deux fois');

        RoundRobin::round(['A', 'B', 'A'], 0);
    }

    /**
     * @param list<TeamRoundPairing> $rounds
     *
     * @return list<list<array{string, string}>>
     */
    private static function roundsOf(array $rounds): array
    {
        return \array_map(static fn (TeamRoundPairing $round): array => self::pairs($round->matches), $rounds);
    }

    /**
     * Les matchs de tous les tours, à la suite, dans l'ordre où ils se jouent.
     *
     * @param list<TeamRoundPairing> $rounds
     *
     * @return list<TeamPairing>
     */
    private static function flat(array $rounds): array
    {
        return \array_merge(...\array_map(static fn (TeamRoundPairing $round): array => $round->matches, $rounds));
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
