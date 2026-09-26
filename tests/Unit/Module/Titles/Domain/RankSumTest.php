<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Titles\Domain;

use App\Module\Titles\Domain\RankSum;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le champion absolu (MVP-24, doc/03-flow-partie.md §8).
 *
 * Tout ce qui décide du titre tient ici : la somme des rangs, le départage, le
 * sort de celui qui manque à un classement, et la projection des classements
 * de personnes sur une population commune. Rien n'a besoin de la base — le
 * service qui appelle a déjà lu les quatre classements.
 */
final class RankSumTest extends TestCase
{
    #[TestDox('La plus petite somme des quatre rangs prend le titre')]
    public function testTheSmallestSumOfTheFourRanksTakesTheTitle(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob', 'chloe'],
            individual: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
            team: ['alice' => 2, 'bob' => 1, 'chloe' => 3],
            bettors: ['alice' => 3, 'bob' => 1, 'chloe' => 2],
            creators: ['alice' => 2, 'bob' => 3, 'chloe' => 1],
        );

        // Sommes calculées à la main : bob 7, alice 8, chloe 9.
        self::assertSame(['bob', 'alice', 'chloe'], \array_map(static fn ($row) => $row->participantId, $rows));
        self::assertSame([7, 8, 9], \array_map(static fn ($row) => $row->total, $rows));
        self::assertSame([1, 2, 3], \array_map(static fn ($row) => $row->rank, $rows));
    }

    #[TestDox('Absent d\'un classement, on y prend le rang du dernier, plus un')]
    public function testMissingFromARankingTakesTheLastRankPlusOne(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob', 'chloe'],
            individual: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
            team: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
            // Chloé n'a pas parié. Alice et Bob sont à égalité, donc le
            // dernier rang **attribué** vaut 1 — et non 2, qui serait le
            // nombre de lignes.
            bettors: ['alice' => 1, 'bob' => 1],
            creators: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
        );

        $chloe = $rows[2];

        self::assertSame('chloe', $chloe->participantId);
        self::assertSame([3, 3, 2, 3], $chloe->ranks);
        self::assertSame(11, $chloe->total);
    }

    #[TestDox('Sans équipe, on prend le rang de la dernière équipe, plus un')]
    public function testWithoutATeamOneTakesTheLastTeamRankPlusOne(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob', 'chloe'],
            individual: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
            // Chloé est arrivée le dimanche : aucune équipe ne l'a prise.
            team: ['alice' => 1, 'bob' => 2],
            bettors: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
            creators: ['alice' => 1, 'bob' => 2, 'chloe' => 3],
        );

        self::assertSame([3, 3, 3, 3], $rows[2]->ranks);
    }

    #[TestDox('Un classement de personnes est projeté sur la population du titre avant d\'être sommé')]
    public function testARankingOfPeopleIsProjectedOntoTheTitlePopulationBeforeBeingSummed(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob'],
            individual: ['alice' => 1, 'bob' => 2],
            team: ['alice' => 1, 'bob' => 2],
            // Zoé est spectatrice : elle parie, mais ne joue pas et n'est
            // donc pas candidate au titre. Sa place de tête ne doit pas
            // repousser d'un rang tous les joueurs.
            bettors: ['zoe' => 1, 'alice' => 2, 'bob' => 3],
            creators: ['alice' => 1, 'bob' => 2],
        );

        self::assertSame([1, 1, 1, 1], $rows[0]->ranks);
        self::assertSame(4, $rows[0]->total);
        self::assertSame([2, 2, 2, 2], $rows[1]->ranks);
    }

    #[TestDox('La projection garde les ex æquo du classement d\'origine')]
    public function testTheProjectionKeepsTheTiesOfTheOriginalRanking(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob', 'chloe'],
            individual: ['alice' => 1, 'bob' => 1, 'chloe' => 3],
            team: ['alice' => 1, 'bob' => 1, 'chloe' => 3],
            bettors: ['zoe' => 1, 'alice' => 2, 'bob' => 2, 'chloe' => 4],
            creators: ['alice' => 1, 'bob' => 1, 'chloe' => 3],
        );

        // Alice et Bob restent à égalité une fois Zoé retirée, et Chloé reprend
        // le compte derrière elles.
        self::assertSame([1, 1, 3], \array_map(static fn ($row) => $row->ranks[2], $rows));
    }

    #[TestDox('Le rang d\'équipe reste celui de l\'équipe, quelle que soit sa taille')]
    public function testTheTeamRankStaysTheTeamsOwnRankWhateverItsSize(): void
    {
        $population = [];
        $individual = [];
        $team = [];

        // Vingt-quatre joueurs, quatre équipes de six : la salle compte quatre
        // équipes, et le mur doit annoncer « équipe 2 » pour un membre de la
        // deuxième — pas « équipe 7 » (doc/03-flow-partie.md §8, récit 12).
        for ($i = 1; $i <= 24; ++$i) {
            $id = \sprintf('p%02d', $i);
            $population[] = $id;
            $individual[$id] = $i;
            $team[$id] = \intdiv($i - 1, 6) + 1;
        }

        $rows = RankSum::of($population, $individual, $team, $individual, $individual);
        $teamRanks = [];

        foreach ($rows as $row) {
            $teamRanks[$row->participantId] = $row->ranks[1];
        }

        self::assertSame(1, $teamRanks['p01']);
        self::assertSame(2, $teamRanks['p07']);
        self::assertSame(3, $teamRanks['p13']);
        self::assertSame(4, $teamRanks['p24']);
    }

    #[TestDox('À somme égale, le meilleur rang au classement individuel départage')]
    public function testOnEqualSumsTheBestIndividualRankDecides(): void
    {
        $rows = RankSum::of(
            ['alice', 'bob'],
            // Le classement individuel est le premier des quatre : c'est lui
            // qui départage (doc/03-flow-partie.md §8).
            individual: ['alice' => 2, 'bob' => 1],
            team: ['alice' => 1, 'bob' => 2],
            bettors: ['alice' => 1, 'bob' => 2],
            creators: ['alice' => 2, 'bob' => 1],
        );

        self::assertSame([6, 6], \array_map(static fn ($row) => $row->total, $rows));
        self::assertSame(['bob', 'alice'], \array_map(static fn ($row) => $row->participantId, $rows));
    }

    #[TestDox('Deux joueurs que rien ne départage partagent le premier rang')]
    public function testTwoPlayersNothingSeparatesShareTheFirstRank(): void
    {
        // Alice et Bob sont ex æquo aux quatre classements : ni la somme ni le
        // meilleur rang individuel ne les départage, et laisser un identifiant
        // trancher devant la salle serait un départage invisible.
        $tied = ['alice' => 1, 'bob' => 1, 'chloe' => 3];

        $rows = RankSum::of(['alice', 'bob', 'chloe'], $tied, $tied, $tied, $tied);

        self::assertSame([1, 1, 3], \array_map(static fn ($row) => $row->rank, $rows));
    }
}
