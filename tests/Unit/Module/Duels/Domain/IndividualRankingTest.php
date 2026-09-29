<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Domain;

use App\Module\Duels\Domain\DuelOutcome;
use App\Module\Duels\Domain\IndividualRanking;
use App\Module\Duels\Domain\RankingRow;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le classement individuel, calculé sans base (MVP-15,
 * doc/03-flow-partie.md §7, doc/08-appariement-suisse.md §6).
 *
 * C'est la même règle de départage que l'appariement : points, puis Buchholz,
 * puis différence de manches. Elle est ici, et nulle part ailleurs — un
 * classement affiché qui contredirait celui qui apparie serait la pire des
 * surprises du samedi soir.
 */
final class IndividualRankingTest extends TestCase
{
    #[TestDox('Un joueur qui n\'a rien joué figure au classement, à zéro')]
    public function testAPlayerWhoHasPlayedNothingIsRankedAtZero(): void
    {
        $ranking = IndividualRanking::of(['alice'], []);

        self::assertCount(1, $ranking);
        self::assertSame('alice', $ranking[0]->participantId);
        self::assertSame(1, $ranking[0]->rank);
        self::assertSame(0, $ranking[0]->points);
        self::assertSame([0, 0], [$ranking[0]->wins, $ranking[0]->losses]);
        self::assertSame([0, 0], [$ranking[0]->legsFor, $ranking[0]->legsAgainst]);
        self::assertSame(0, $ranking[0]->buchholz);
    }

    #[TestDox('Un duel réglé additionne points, victoires et manches des deux côtés')]
    public function testASettledDuelAddsUpPointsWinsAndLegsOnBothSides(): void
    {
        $ranking = $this->of(['alice', 'bob'], [
            new DuelOutcome('alice', 'bob', 2, 1, 3, 1),
        ]);

        self::assertSame(3, $ranking['alice']->points);
        self::assertSame([1, 0], [$ranking['alice']->wins, $ranking['alice']->losses]);
        self::assertSame([2, 1], [$ranking['alice']->legsFor, $ranking['alice']->legsAgainst]);
        self::assertSame(1, $ranking['alice']->legsDiff());

        self::assertSame(1, $ranking['bob']->points);
        self::assertSame([0, 1], [$ranking['bob']->wins, $ranking['bob']->losses]);
        self::assertSame([1, 2], [$ranking['bob']->legsFor, $ranking['bob']->legsAgainst]);
        self::assertSame(-1, $ranking['bob']->legsDiff());
    }

    #[TestDox('Un duel joker ne compte que pour le joueur d\'en face')]
    public function testAJokerDuelOnlyCountsForThePlayerFacingIt(): void
    {
        // Bob tient le joker face à Alice, et il gagne : il n'en tire ni point,
        // ni victoire, ni manche, et Alice garde ce que le barème donne à son
        // score (#135).
        $ranking = $this->of(['alice', 'bob'], [
            new DuelOutcome('bob', 'alice', 2, 1, 3, 1, 'bob'),
        ]);

        self::assertSame(0, $ranking['bob']->points);
        self::assertSame([0, 0], [$ranking['bob']->wins, $ranking['bob']->losses]);
        self::assertSame([0, 0], [$ranking['bob']->legsFor, $ranking['bob']->legsAgainst]);

        self::assertSame(1, $ranking['alice']->points);
        self::assertSame([0, 1], [$ranking['alice']->wins, $ranking['alice']->losses]);
        self::assertSame([1, 2], [$ranking['alice']->legsFor, $ranking['alice']->legsAgainst]);
    }

    #[TestDox('Le joker entre au Buchholz de celui qu\'il affronte, jamais l\'inverse')]
    public function testTheJokerEntersTheBuchholzOfThePlayerFacingItAndNeverTheOtherWayRound(): void
    {
        // Bob marque 5 points dans son duel à lui, et tient le joker face à
        // Alice. Le duel joker compte pour Alice : la force de son adversaire
        // entre à son Buchholz comme n'importe quel autre. Bob, lui, n'a pas
        // rencontré Alice de son point de vue — ce duel ne compte pas pour lui.
        $ranking = $this->of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('bob', 'chloe', 2, 0, 5, 0),
            new DuelOutcome('bob', 'alice', 2, 1, 3, 1, 'bob'),
        ]);

        self::assertSame(5, $ranking['bob']->points);
        self::assertSame(5, $ranking['alice']->buchholz);
        // Chloé n'a aucun point : le Buchholz de Bob reste à zéro, preuve que
        // le point d'Alice n'y est pas entré.
        self::assertSame(0, $ranking['bob']->buchholz);
    }

    #[TestDox('Le classement descend des points, le premier en tête')]
    public function testTheRankingRunsDownFromThePointsTheLeaderFirst(): void
    {
        $ranking = IndividualRanking::of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('bob', 'alice', 2, 0, 4, 0),
            new DuelOutcome('chloe', 'alice', 2, 1, 3, 1),
        ]);

        self::assertSame(['bob', 'chloe', 'alice'], \array_map(
            static fn (RankingRow $row): string => $row->participantId,
            $ranking,
        ));
        self::assertSame([1, 2, 3], \array_map(
            static fn (RankingRow $row): int => $row->rank,
            $ranking,
        ));
    }

    #[TestDox('Le Buchholz somme les points de ceux qu\'on a croisés')]
    public function testTheBuchholzSumsThePointsOfThoseWeHaveFaced(): void
    {
        // Bob bat Alice, puis Alice bat Chloé : le Buchholz d'Alice vaut les
        // points de Bob (4) plus ceux de Chloé (1).
        $ranking = $this->of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('bob', 'alice', 2, 0, 4, 0),
            new DuelOutcome('alice', 'chloe', 2, 1, 3, 1),
        ]);

        self::assertSame(5, $ranking['alice']->buchholz);
        // Bob et Chloé n'ont croisé qu'Alice, et lisent donc ses trois points.
        self::assertSame(3, $ranking['bob']->buchholz);
        self::assertSame(3, $ranking['chloe']->buchholz);
    }

    #[TestDox('À points égaux, le Buchholz tranche')]
    public function testAtEqualPointsTheBuchholzDecides(): void
    {
        // Alice et Bob ont 4 points chacun ; Alice a battu Chloé, qui en a 3,
        // Bob a battu David, qui n'en a qu'un.
        $ranking = IndividualRanking::of(['alice', 'bob', 'chloe', 'david'], [
            new DuelOutcome('alice', 'chloe', 2, 0, 4, 0),
            new DuelOutcome('bob', 'david', 2, 0, 4, 0),
            new DuelOutcome('chloe', 'david', 2, 1, 3, 1),
        ]);

        self::assertSame(['alice', 'bob'], [$ranking[0]->participantId, $ranking[1]->participantId]);
        self::assertSame([3, 1], [$ranking[0]->buchholz, $ranking[1]->buchholz]);
    }

    #[TestDox('À Buchholz égal, la différence de manches tranche')]
    public function testAtEqualBuchholzTheLegDifferenceDecides(): void
    {
        // Même adversaire battu, mêmes points : seul l'écart en manches sépare
        // un 2–0 d'un 2–1.
        $ranking = IndividualRanking::of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('alice', 'chloe', 2, 1, 4, 0),
            new DuelOutcome('bob', 'chloe', 2, 0, 4, 0),
        ]);

        self::assertSame('bob', $ranking[0]->participantId);
        self::assertSame('alice', $ranking[1]->participantId);
    }

    #[TestDox('Un 3–1 passe devant un 3–2, que le barème paie pareil')]
    public function testAThreeOneComesAheadOfAThreeTwoThatTheScalePaysTheSame(): void
    {
        // Le barème de l'édition (#134) donne 3 points au vainqueur d'un 3–1
        // comme à celui d'un 3–2, et 1 point aux deux perdants. Les deux issues
        // ne sont pas confondues pour autant : la différence de manches les
        // sépare, troisième cran du départage.
        $ranking = IndividualRanking::of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('alice', 'chloe', 3, 2, 3, 1),
            new DuelOutcome('bob', 'chloe', 3, 1, 3, 1),
        ]);

        self::assertSame([3, 3], [$ranking[0]->points, $ranking[1]->points]);
        self::assertSame('bob', $ranking[0]->participantId);
        self::assertSame('alice', $ranking[1]->participantId);
        self::assertSame([2, 1], [$ranking[0]->legsDiff(), $ranking[1]->legsDiff()]);
    }

    #[TestDox('Deux joueurs que rien ne sépare partagent leur rang')]
    public function testTwoPlayersThatNothingSeparatesShareTheirRank(): void
    {
        $ranking = IndividualRanking::of(['alice', 'bob', 'chloe'], [
            new DuelOutcome('alice', 'chloe', 2, 0, 4, 0),
            new DuelOutcome('bob', 'chloe', 2, 0, 4, 0),
        ]);

        // Alice et Bob sont premiers ex æquo ; Chloé est troisième, pas
        // deuxième — le rang suivant saute le nombre d'ex æquo.
        self::assertSame([1, 1, 3], \array_map(
            static fn (RankingRow $row): int => $row->rank,
            $ranking,
        ));
    }

    #[TestDox('Le classement ne montre que les joueurs qu\'on lui donne')]
    public function testTheRankingOnlyShowsThePlayersItIsGiven(): void
    {
        // Un forfait sort de l'appariement, mais les duels qu'il a joués
        // comptent toujours pour ceux qui restent — points et Buchholz.
        $ranking = $this->of(['alice'], [
            new DuelOutcome('alice', 'parti', 2, 0, 4, 0),
            new DuelOutcome('parti', 'bob', 2, 0, 4, 0),
        ]);

        self::assertCount(1, $ranking);
        self::assertSame(4, $ranking['alice']->points);
        self::assertSame(4, $ranking['alice']->buchholz);
    }

    #[TestDox('Le même classement sort deux fois pareil, quel que soit l\'ordre donné')]
    public function testTheSameRankingComesOutTwiceTheSameWhateverTheOrderGiven(): void
    {
        $outcomes = [new DuelOutcome('alice', 'bob', 2, 0, 4, 0)];

        $first = IndividualRanking::of(['alice', 'bob', 'chloe'], $outcomes);
        $second = IndividualRanking::of(['chloe', 'bob', 'alice'], $outcomes);

        self::assertEquals($first, $second);
    }

    #[TestDox('Une pénalité retire ses points au sanctionné, et le fait descendre')]
    public function testAPenaltyTakesItsPointsFromTheSanctionedPlayer(): void
    {
        $outcomes = [
            new DuelOutcome('alice', 'bob', 2, 0, 4, 0),
            new DuelOutcome('alice', 'chloe', 2, 1, 3, 1),
            new DuelOutcome('chloe', 'bob', 2, 0, 4, 0),
        ];

        $ranking = $this->of(['alice', 'bob', 'chloe'], $outcomes, ['alice' => -3]);

        // Alice mène à 7 points ; le match arrangé lui en coûte 3, et Chloé
        // (4 points) lui passe devant.
        self::assertSame(4, $ranking['alice']->points);
        self::assertSame(-3, $ranking['alice']->penalty);
        self::assertSame(2, $ranking['alice']->rank);
        self::assertSame(1, $ranking['chloe']->rank);
    }

    #[TestDox('Une pénalité ne déplace pas le Buchholz de ceux qui ont croisé le sanctionné')]
    public function testAPenaltyLeavesTheBuchholzOfItsOpponentsAlone(): void
    {
        $outcomes = [
            new DuelOutcome('alice', 'bob', 2, 0, 4, 0),
            new DuelOutcome('alice', 'chloe', 2, 1, 3, 1),
        ];

        $sanctioned = $this->of(['alice', 'bob', 'chloe'], $outcomes, ['alice' => -3]);
        $intact = $this->of(['alice', 'bob', 'chloe'], $outcomes);

        self::assertSame($intact['bob']->buchholz, $sanctioned['bob']->buchholz);
        self::assertSame($intact['chloe']->buchholz, $sanctioned['chloe']->buchholz);
    }

    #[TestDox('Sans pénalité, la ligne en porte zéro')]
    public function testWithoutAPenaltyTheRowCarriesZero(): void
    {
        $ranking = IndividualRanking::of(['alice'], []);

        self::assertSame(0, $ranking[0]->penalty);
    }

    /**
     * @param list<string>       $playerIds
     * @param list<DuelOutcome>  $outcomes
     * @param array<string, int> $penalties
     *
     * @return array<string, RankingRow>
     */
    private function of(array $playerIds, array $outcomes, array $penalties = []): array
    {
        $rows = [];

        foreach (IndividualRanking::of($playerIds, $outcomes, $penalties) as $row) {
            $rows[$row->participantId] = $row;
        }

        return $rows;
    }
}
