<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les scores qu'un format en N manches gagnantes peut produire, et la règle
 * qu'un barème doit tenir : une ligne par score possible, des deux côtés, et
 * aucune autre (#134). La configuration la juge à la compilation, les règles
 * d'une partie à chaque écriture (#171).
 */
final class Scale
{
    /**
     * @return list<string> « 3-0 », « 3-1 »…, vainqueur d'abord puis perdant
     */
    public static function scoresFor(int $legsToWin): array
    {
        $scores = [];

        for ($loser = 0; $loser < $legsToWin; ++$loser) {
            $scores[] = \sprintf('%d-%d', $legsToWin, $loser);
            $scores[] = \sprintf('%d-%d', $loser, $legsToWin);
        }

        return $scores;
    }

    /**
     * Les scores qui manquent au barème, ou qu'il a en trop.
     *
     * @param array<array-key, mixed> $points
     *
     * @return list<string> vide quand le barème couvre exactement son format
     */
    public static function mismatches(int $legsToWin, array $points): array
    {
        $expected = self::scoresFor($legsToWin);
        $written = \array_map('strval', \array_keys($points));

        return [...\array_diff($expected, $written), ...\array_diff($written, $expected)];
    }

    /**
     * Les lignes d'un barème dans l'ordre de lecture : les victoires de la
     * plus nette à la plus serrée, puis les défaites. Postgres range les clés
     * d'un `jsonb` à sa façon ; relu, un barème repasse par ici (#172).
     *
     * @param array<string, int> $points
     *
     * @return array<string, int>
     */
    public static function inReadingOrder(int $legsToWin, array $points): array
    {
        $ordered = [];

        foreach (\array_keys(self::byDefault($legsToWin)) as $score) {
            if (\array_key_exists($score, $points)) {
                $ordered[$score] = $points[$score];
            }
        }

        // Ce qui ne relève pas du format reste, à la fin : la validation des
        // règles le refusera en le nommant.
        return $ordered + $points;
    }

    /**
     * Le barème qu'un format reçoit quand l'organisateur change le nombre de
     * manches (#172), sur le modèle de l'édition 2 : 4 points pour une
     * victoire sans perdre une manche, 3 pour les autres victoires, 1 au
     * perdant qui a pris une manche, 0 sinon. À 3 manches, c'est celui de
     * `betclash.yaml`.
     *
     * @return array<string, int>
     */
    public static function byDefault(int $legsToWin): array
    {
        // Dans l'ordre où `betclash.yaml` les écrit, et où l'écran les lit :
        // les victoires de la plus nette à la plus serrée, puis les défaites.
        $points = [];

        for ($loser = 0; $loser < $legsToWin; ++$loser) {
            $points[\sprintf('%d-%d', $legsToWin, $loser)] = 0 === $loser ? 4 : 3;
        }

        for ($winner = $legsToWin - 1; $winner >= 0; --$winner) {
            $points[\sprintf('%d-%d', $winner, $legsToWin)] = $winner > 0 ? 1 : 0;
        }

        return $points;
    }
}
