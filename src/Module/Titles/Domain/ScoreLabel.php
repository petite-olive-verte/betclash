<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Un score mis en mots pour la cérémonie, figé avec le titre : le détail d'un
 * podium, et la case du tableau du champion absolu (#256).
 *
 * Le pluriel suit le français : zéro et un au singulier. Le net en jetons est
 * signé, sauf zéro. Une case du tableau est étroite quand toute la salle y
 * tient : `short` y abrège « points » en « pts ».
 */
final class ScoreLabel
{
    public static function points(int $points, bool $short = false): string
    {
        return self::count($points, $short ? 'pt' : 'point');
    }

    public static function votes(int $points, bool $short = false): string
    {
        return self::points($points, $short).' de vote';
    }

    public static function tokens(int $net): string
    {
        return (0 === $net ? '0' : \sprintf('%+d', $net)).' '.self::noun($net, 'jeton');
    }

    private static function count(int $value, string $noun): string
    {
        return $value.' '.self::noun($value, $noun);
    }

    private static function noun(int $value, string $noun): string
    {
        return \abs($value) > 1 ? $noun.'s' : $noun;
    }
}
