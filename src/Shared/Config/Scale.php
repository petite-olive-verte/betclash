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
}
