<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le classement individuel, tiré des seuls duels réglés (MVP-15,
 * doc/03-flow-partie.md §7).
 *
 * Départage du §6 de doc/08-appariement-suisse.md : **points, puis Buchholz,
 * puis différence de manches**. C'est la seule implémentation de cette règle
 * du dépôt — l'appariement s'en sert aussi, par `GenerateRound`. Deux règles
 * qui divergeraient donneraient un tour apparié sur un classement que
 * personne ne voit à l'écran.
 *
 * Le calcul est **complet**, jamais incrémental : le Buchholz d'un joueur
 * bouge quand un duel où il n'était pas se règle. Une édition tient en une
 * vingtaine de duels ; il n'y a rien à optimiser ici.
 *
 * Ce qu'il ne compte pas : les byes. doc/08 §1 leur promet des points et une
 * place au Buchholz, mais rien dans le modèle ne les leur donne encore —
 * `Duel::bye()` ne fige aucun point. Le classement s'en tient donc aux duels
 * réglés, comme le classement provisoire de l'appariement avant lui.
 */
final class IndividualRanking
{
    private function __construct()
    {
    }

    /**
     * @param list<string>      $participantIds les joueurs à classer, dans n'importe quel ordre
     * @param list<DuelOutcome> $outcomes       les duels réglés de l'édition
     *
     * @return list<RankingRow> du premier au dernier
     */
    public static function of(array $participantIds, array $outcomes): array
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
        /** @var array<string, list<string>> $opponents */
        $opponents = [];

        foreach ($outcomes as $outcome) {
            $points[$outcome->winnerId] = ($points[$outcome->winnerId] ?? 0) + $outcome->winnerPoints;
            $wins[$outcome->winnerId] = ($wins[$outcome->winnerId] ?? 0) + 1;
            $legsFor[$outcome->winnerId] = ($legsFor[$outcome->winnerId] ?? 0) + $outcome->winnerLegs;
            $legsAgainst[$outcome->winnerId] = ($legsAgainst[$outcome->winnerId] ?? 0) + $outcome->loserLegs;
            $opponents[$outcome->winnerId][] = $outcome->loserId;

            $points[$outcome->loserId] = ($points[$outcome->loserId] ?? 0) + $outcome->loserPoints;
            $losses[$outcome->loserId] = ($losses[$outcome->loserId] ?? 0) + 1;
            $legsFor[$outcome->loserId] = ($legsFor[$outcome->loserId] ?? 0) + $outcome->loserLegs;
            $legsAgainst[$outcome->loserId] = ($legsAgainst[$outcome->loserId] ?? 0) + $outcome->winnerLegs;
            $opponents[$outcome->loserId][] = $outcome->winnerId;
        }

        $rows = [];

        foreach ($participantIds as $id) {
            // Le Buchholz se lit une fois tous les points connus : il somme
            // ceux des adversaires croisés, y compris ceux qu'on ne classe pas.
            $buchholz = 0;

            foreach ($opponents[$id] ?? [] as $opponent) {
                $buchholz += $points[$opponent] ?? 0;
            }

            $rows[] = new RankingRow(
                $id,
                0,
                $points[$id] ?? 0,
                $wins[$id] ?? 0,
                $losses[$id] ?? 0,
                $legsFor[$id] ?? 0,
                $legsAgainst[$id] ?? 0,
                $buchholz,
            );
        }

        \usort($rows, static function (RankingRow $a, RankingRow $b): int {
            // Deux lignes que le départage ne sépare pas se rangent par
            // identifiant : le classement doit sortir deux fois pareil, sans
            // quoi l'écran maître s'agite pour rien à chaque duel.
            return [self::keyOf($b), $a->participantId] <=> [self::keyOf($a), $b->participantId];
        });

        return self::ranked($rows);
    }

    /**
     * Le rang, posé après le tri : les ex æquo sur le triplet de départage le
     * partagent, et le suivant reprend au nombre de lignes déjà passées
     * (1, 2, 2, 4). Un ex æquo affiché est plus honnête qu'un ordre inventé.
     *
     * @param list<RankingRow> $rows
     *
     * @return list<RankingRow>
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

            $ranked[] = new RankingRow($row->participantId, $rank, $row->points, $row->wins, $row->losses, $row->legsFor, $row->legsAgainst, $row->buchholz);
            $previous = $row;
        }

        return $ranked;
    }

    /**
     * @return array{int, int, int}
     */
    private static function keyOf(RankingRow $row): array
    {
        return [$row->points, $row->buchholz, $row->legsDiff()];
    }
}
