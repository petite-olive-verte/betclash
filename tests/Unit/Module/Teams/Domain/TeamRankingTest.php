<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeamMatch;
use App\Module\Teams\Domain\TeamMatchOutcome;
use App\Module\Teams\Domain\TeamRanking;
use App\Module\Teams\Domain\TeamRankingRow;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le classement par équipe, calculé sans base (MVP-21).
 *
 * Le départage est celui de doc/03-flow-partie.md §8 pour le titre *Équipe
 * championne* : **points, puis différence de manches**. Deux clés de plus
 * derrière — manches gagnées, puis rang d'équipe — pour que l'ordre sorte
 * deux fois pareil : le mur se repeint à chaque match réglé, et un tri
 * instable le ferait s'agiter pour rien.
 *
 * Comme le classement individuel, il se recalcule **entier** depuis les
 * matchs réglés : rien ici ne s'incrémente.
 */
final class TeamRankingTest extends TestCase
{
    /** Le barème de l'édition, celui de `config/betclash.yaml`. */
    private const array BAREME = ['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0];

    #[TestDox('Sans match réglé, toutes les équipes sont premières à zéro point')]
    public function testWithoutASettledMatchEveryTeamIsFirstOnZeroPoints(): void
    {
        $ranking = TeamRanking::of(['alice' => 1, 'zoe' => 2], []);

        self::assertSame(['alice', 'zoe'], self::teams($ranking));
        self::assertSame([1, 1], \array_map(static fn (TeamRankingRow $row): int => $row->rank, $ranking));
        self::assertSame([0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->points, $ranking));
    }

    #[TestDox('Le vainqueur d\'un 2–0 prend quatre points, le perdant aucun')]
    public function testTheWinnerOfATwoNilTakesFourPointsAndTheLoserNone(): void
    {
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2],
            [self::match('zoe', 'alice', 2, 0)],
        );

        self::assertSame(['zoe', 'alice'], self::teams($ranking));
        self::assertSame([4, 0], \array_map(static fn (TeamRankingRow $row): int => $row->points, $ranking));
        self::assertSame([1, 0], \array_map(static fn (TeamRankingRow $row): int => $row->wins, $ranking));
        self::assertSame([0, 1], \array_map(static fn (TeamRankingRow $row): int => $row->losses, $ranking));
    }

    #[TestDox('Un 2–1 rapporte moins qu\'un 2–0, et le perdant y gagne un point')]
    public function testATightWinIsWorthLessThanACleanOneAndTheLoserScores(): void
    {
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2],
            [self::match('alice', 'zoe', 2, 1)],
        );

        self::assertSame([3, 1], \array_map(static fn (TeamRankingRow $row): int => $row->points, $ranking));
    }

    #[TestDox('À points égaux, la différence de manches départage')]
    public function testOnEqualPointsTheLegDifferenceDecides(): void
    {
        // Alice a gagné 2–0, et rien d'autre : quatre points, deux manches
        // d'avance. Karim a gagné 2–1 puis perdu 1–2 : quatre points aussi,
        // mais il rend autant de manches qu'il en prend. Alice est devant.
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2, 'karim' => 3, 'bob' => 4],
            [
                self::match('alice', 'zoe', 2, 0),
                self::match('karim', 'bob', 2, 1),
                self::match('zoe', 'karim', 2, 1),
            ],
        );

        $alice = self::rowOf($ranking, 'alice');
        $karim = self::rowOf($ranking, 'karim');

        self::assertSame(4, $alice->points);
        self::assertSame(4, $karim->points);
        self::assertSame(2, $alice->legsDiff());
        self::assertSame(0, $karim->legsDiff());
        self::assertLessThan($karim->rank, $alice->rank);
    }

    #[TestDox('À points et différence égaux, les manches gagnées départagent')]
    public function testOnEqualPointsAndDifferenceTheLegsWonDecide(): void
    {
        // Alice a gagné 2–1 puis perdu 1–2 : quatre points, différence nulle,
        // trois manches gagnées. Karim a gagné 2–0 puis perdu 0–2 : quatre
        // points, différence nulle aussi, mais deux manches seulement. Seule
        // la troisième clé les sépare.
        $ranking = TeamRanking::of(
            ['alice' => 1, 'karim' => 2, 'zoe' => 3, 'bob' => 4],
            [
                self::match('alice', 'zoe', 2, 1),
                self::match('bob', 'alice', 2, 1),
                self::match('karim', 'zoe', 2, 0),
                self::match('bob', 'karim', 2, 0),
            ],
        );

        $alice = self::rowOf($ranking, 'alice');
        $karim = self::rowOf($ranking, 'karim');

        self::assertSame($karim->points, $alice->points);
        self::assertSame($karim->legsDiff(), $alice->legsDiff());
        self::assertSame(3, $alice->legsFor);
        self::assertSame(2, $karim->legsFor);
        self::assertLessThan($karim->rank, $alice->rank);
    }

    #[TestDox('Deux équipes que rien ne sépare partagent le rang, et la suivante saute')]
    public function testTwoTeamsNothingSeparatesShareTheRankAndTheNextOneSkips(): void
    {
        // Alice et Zoé battent toutes deux Karim 2–0 : mêmes points, même
        // différence de manches, mêmes manches gagnées.
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2, 'karim' => 3],
            [
                self::match('alice', 'karim', 2, 0),
                self::match('zoe', 'karim', 2, 0),
            ],
        );

        self::assertSame([1, 1, 3], \array_map(static fn (TeamRankingRow $row): int => $row->rank, $ranking));
        self::assertSame(['alice', 'zoe', 'karim'], self::teams($ranking));
    }

    #[TestDox('Un match gagné au départage, 18–18, se classe : une victoire, une différence nulle')]
    public function testAMatchWonOnTheTiebreakIsRankedAsAWinWithNoDifference(): void
    {
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2],
            [new TeamMatchOutcome('zoe', 'alice', 18, 18, 4, 0)],
        );

        self::assertSame(['zoe', 'alice'], self::teams($ranking));
        self::assertSame([1, 0], \array_map(static fn (TeamRankingRow $row): int => $row->wins, $ranking));
        self::assertSame([0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->legsDiff(), $ranking));
        self::assertSame([18, 18], \array_map(static fn (TeamRankingRow $row): int => $row->legsFor, $ranking));
    }

    #[TestDox('Une bataille gagnée compte une victoire au gain donné, sans écart ni défaite pour les autres')]
    public function testABattleWonCountsAWinWithoutLossesForTheOthers(): void
    {
        $ranking = TeamRanking::of(['alice' => 1, 'zoe' => 2, 'karim' => 3], [], [['karim', 4]]);

        self::assertSame(['karim', 'alice', 'zoe'], self::teams($ranking));
        self::assertSame([4, 0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->points, $ranking));
        self::assertSame([1, 0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->wins, $ranking));
        self::assertSame([0, 0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->losses, $ranking));
        self::assertSame([0, 0, 0], \array_map(static fn (TeamRankingRow $row): int => $row->legsDiff(), $ranking));
    }

    #[TestDox('La bataille s\'ajoute aux matchs : son vainqueur passe devant à victoires égales')]
    public function testABattleAddsToTheMatches(): void
    {
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2],
            [self::match('alice', 'zoe', 2, 1)],
            [['zoe', 4]],
        );

        self::assertSame(['zoe', 'alice'], self::teams($ranking));
        self::assertSame([5, 3], \array_map(static fn (TeamRankingRow $row): int => $row->points, $ranking));
        self::assertSame([1, 1], \array_map(static fn (TeamRankingRow $row): int => $row->wins, $ranking));
    }

    #[TestDox('Un vainqueur qui marque moins que le perdant ne se règle pas')]
    public function testAWinnerWhoScoredLessIsRefused(): void
    {
        $this->expectException(InvalidTeamMatch::class);

        new TeamMatchOutcome('zoe', 'alice', 17, 18, 4, 0);
    }

    #[TestDox('Une équipe qui n\'a encore rien joué figure au classement, en bas')]
    public function testATeamThatHasNotPlayedYetIsRankedLast(): void
    {
        $ranking = TeamRanking::of(
            ['alice' => 1, 'zoe' => 2, 'karim' => 3],
            [self::match('zoe', 'alice', 2, 0)],
        );

        self::assertSame(['zoe', 'karim', 'alice'], self::teams($ranking));
        self::assertSame(0, self::rowOf($ranking, 'karim')->points);
    }

    private static function match(string $winner, string $loser, int $winnerLegs, int $loserLegs): TeamMatchOutcome
    {
        return new TeamMatchOutcome(
            $winner,
            $loser,
            $winnerLegs,
            $loserLegs,
            self::BAREME[\sprintf('%d-%d', $winnerLegs, $loserLegs)],
            self::BAREME[\sprintf('%d-%d', $loserLegs, $winnerLegs)],
        );
    }

    /**
     * @param list<TeamRankingRow> $ranking
     *
     * @return list<string>
     */
    private static function teams(array $ranking): array
    {
        return \array_map(static fn (TeamRankingRow $row): string => $row->teamId, $ranking);
    }

    /**
     * @param list<TeamRankingRow> $ranking
     */
    private static function rowOf(array $ranking, string $teamId): TeamRankingRow
    {
        foreach ($ranking as $row) {
            if ($row->teamId === $teamId) {
                return $row;
            }
        }

        self::fail(\sprintf('L\'équipe %s manque au classement.', $teamId));
    }
}
