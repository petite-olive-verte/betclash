<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Le classement par équipe, tiré des seuls matchs réglés (MVP-21,
 * doc/03-flow-partie.md §8).
 *
 * Départage : **points, puis différence de manches**, ce que le §8 fixe pour
 * le titre *Équipe championne*. Deux clés de plus derrière — manches
 * gagnées, puis rang d'équipe — que la doc ne donne pas : elles sont là pour
 * que le tri soit total. Le mur se repeint à chaque match réglé, et deux
 * équipes que rien ne sépare ne doivent pas échanger leurs lignes d'un
 * rafraîchissement à l'autre.
 *
 * Le calcul est **complet**, jamais incrémental, pour la raison qui vaut déjà
 * chez `Duels\Domain\IndividualRanking` : six matchs se recomptent en rien, et
 * un delta se tromperait en silence.
 */
final class TeamRanking
{
    private function __construct()
    {
    }

    /**
     * @param array<string, int>       $seeds    les équipes à classer, chacune avec son rang
     * @param list<TeamMatchOutcome>   $outcomes les matchs réglés de l'édition
     * @param list<array{string, int}> $battles  les batailles réglées (#278) : l'équipe gagnante et ce que sa victoire vaut
     *
     * @return list<TeamRankingRow> de la première à la dernière
     */
    public static function of(array $seeds, array $outcomes, array $battles = []): array
    {
        /** @var array<string, int> $points */
        $points = [];
        /** @var array<string, int> $wins */
        $wins = [];
        /** @var array<string, int> $losses */
        $losses = [];
        /** @var array<string, int> $legsFor */
        $legsFor = [];
        /** @var array<string, int> $legsAgainst */
        $legsAgainst = [];

        foreach ($outcomes as $outcome) {
            $points[$outcome->winnerTeamId] = ($points[$outcome->winnerTeamId] ?? 0) + $outcome->winnerPoints;
            $wins[$outcome->winnerTeamId] = ($wins[$outcome->winnerTeamId] ?? 0) + 1;
            $legsFor[$outcome->winnerTeamId] = ($legsFor[$outcome->winnerTeamId] ?? 0) + $outcome->winnerLegs;
            $legsAgainst[$outcome->winnerTeamId] = ($legsAgainst[$outcome->winnerTeamId] ?? 0) + $outcome->loserLegs;

            $points[$outcome->loserTeamId] = ($points[$outcome->loserTeamId] ?? 0) + $outcome->loserPoints;
            $losses[$outcome->loserTeamId] = ($losses[$outcome->loserTeamId] ?? 0) + 1;
            $legsFor[$outcome->loserTeamId] = ($legsFor[$outcome->loserTeamId] ?? 0) + $outcome->loserLegs;
            $legsAgainst[$outcome->loserTeamId] = ($legsAgainst[$outcome->loserTeamId] ?? 0) + $outcome->winnerLegs;
        }

        // Une bataille gagnée compte une victoire, sans adversaire ni écart
        // (#278) : toutes les équipes y jouaient ensemble.
        foreach ($battles as [$teamId, $battlePoints]) {
            $points[$teamId] = ($points[$teamId] ?? 0) + $battlePoints;
            $wins[$teamId] = ($wins[$teamId] ?? 0) + 1;
        }

        $rows = [];

        foreach ($seeds as $teamId => $seed) {
            $rows[] = new TeamRankingRow(
                $teamId,
                0,
                $points[$teamId] ?? 0,
                $wins[$teamId] ?? 0,
                $losses[$teamId] ?? 0,
                $legsFor[$teamId] ?? 0,
                $legsAgainst[$teamId] ?? 0,
            );
        }

        \usort($rows, static fn (TeamRankingRow $a, TeamRankingRow $b): int => [self::keyOf($b), $seeds[$a->teamId]] <=> [self::keyOf($a), $seeds[$b->teamId]]);

        return self::ranked($rows);
    }

    /**
     * Le rang, posé après le tri : les ex æquo sur le triplet de départage le
     * partagent, et la suivante reprend au nombre de lignes déjà passées
     * (1, 1, 3). Un ex æquo affiché est plus honnête qu'un ordre inventé —
     * c'est déjà la règle du classement individuel.
     *
     * @param list<TeamRankingRow> $rows
     *
     * @return list<TeamRankingRow>
     */
    private static function ranked(array $rows): array
    {
        $ranked = [];
        $rank = 0;
        $previous = null;

        foreach ($rows as $index => $row) {
            if (null === $previous || self::keyOf($previous) !== self::keyOf($row)) {
                $rank = $index + 1;
            }

            $ranked[] = new TeamRankingRow($row->teamId, $rank, $row->points, $row->wins, $row->losses, $row->legsFor, $row->legsAgainst);
            $previous = $row;
        }

        return $ranked;
    }

    /**
     * @return array{int, int, int}
     */
    private static function keyOf(TeamRankingRow $row): array
    {
        return [$row->points, $row->legsDiff(), $row->legsFor];
    }
}
