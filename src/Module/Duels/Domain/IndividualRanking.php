<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le classement individuel, tiré des seuls duels réglés (MVP-15,
 * doc/03-flow-partie.md §7).
 *
 * Départage du §6 de doc/08-appariement-suisse.md : **points, puis Buchholz,
 * puis différence de manches**. C'est la seule implémentation de cette règle
 * du dépôt, et le seul appelant est `RecomputeRanking` : tout ce qui affiche
 * ou relit un rang passe par l'instantané qu'il écrit.
 *
 * Le calcul est **complet**, jamais incrémental : le Buchholz d'un joueur
 * bouge quand un duel où il n'était pas se règle. Une édition tient en une
 * vingtaine de duels ; il n'y a rien à optimiser ici.
 *
 * Ce qu'il ne compte pas : le camp qui **tient** le joker. Un duel joker est un
 * duel réglé comme un autre depuis #135 — il a deux joueurs, un vainqueur et
 * des manches — mais celui qui tenait le joker n'en tire ni point, ni victoire,
 * ni défaite, ni manche, et il ne rencontre personne au sens du Buchholz. Le
 * joueur d'en face, lui, en tire tout : le duel compte pour lui comme un autre,
 * et son adversaire entre à son Buchholz.
 */
final class IndividualRanking
{
    private function __construct()
    {
    }

    /**
     * @param list<string>       $participantIds les joueurs à classer, dans n'importe quel ordre
     * @param list<DuelOutcome>  $outcomes       les duels réglés de l'édition
     * @param array<string, int> $penalties      les points retirés par le commissaire, négatifs
     *
     * @return list<RankingRow> du premier au dernier
     */
    public static function of(array $participantIds, array $outcomes, array $penalties = []): array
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
            // Le camp qui tenait le joker ne prend rien de ce duel — ni point,
            // ni victoire, ni manche, ni adversaire au Buchholz : il ne compte
            // pas pour lui (#135). L'autre prend tout, comme d'un duel ordinaire.
            if ($outcome->jokerId !== $outcome->winnerId) {
                $points[$outcome->winnerId] = ($points[$outcome->winnerId] ?? 0) + $outcome->winnerPoints;
                $wins[$outcome->winnerId] = ($wins[$outcome->winnerId] ?? 0) + 1;
                $legsFor[$outcome->winnerId] = ($legsFor[$outcome->winnerId] ?? 0) + $outcome->winnerLegs;
                $legsAgainst[$outcome->winnerId] = ($legsAgainst[$outcome->winnerId] ?? 0) + $outcome->loserLegs;
                $opponents[$outcome->winnerId][] = $outcome->loserId;
            }

            if ($outcome->jokerId !== $outcome->loserId) {
                $points[$outcome->loserId] = ($points[$outcome->loserId] ?? 0) + $outcome->loserPoints;
                $losses[$outcome->loserId] = ($losses[$outcome->loserId] ?? 0) + 1;
                $legsFor[$outcome->loserId] = ($legsFor[$outcome->loserId] ?? 0) + $outcome->loserLegs;
                $legsAgainst[$outcome->loserId] = ($legsAgainst[$outcome->loserId] ?? 0) + $outcome->winnerLegs;
                $opponents[$outcome->loserId][] = $outcome->winnerId;
            }
        }

        $rows = [];

        foreach ($participantIds as $id) {
            // Le Buchholz se lit une fois tous les points connus : il somme
            // ceux des adversaires croisés, y compris ceux qu'on ne classe pas.
            $buchholz = 0;

            foreach ($opponents[$id] ?? [] as $opponent) {
                $buchholz += $points[$opponent] ?? 0;
            }

            // La pénalité se retranche **après** la somme du Buchholz : celui-ci
            // mesure la force des adversaires croisés (doc/08 §6), et une
            // sanction disciplinaire n'est pas un résultat de duel — elle n'a
            // pas à déplacer le rang de joueurs qui n'ont rien fait (MVP-26).
            $penalty = $penalties[$id] ?? 0;

            $rows[] = new RankingRow(
                $id,
                0,
                ($points[$id] ?? 0) + $penalty,
                $wins[$id] ?? 0,
                $losses[$id] ?? 0,
                $legsFor[$id] ?? 0,
                $legsAgainst[$id] ?? 0,
                $buchholz,
                $penalty,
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

            $ranked[] = new RankingRow($row->participantId, $rank, $row->points, $row->wins, $row->losses, $row->legsFor, $row->legsAgainst, $row->buchholz, $row->penalty);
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
