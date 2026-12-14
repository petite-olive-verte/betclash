<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * La couleur d'une équipe, déduite de son rang (#283, ADR-056) : de 1 à
 * {@see self::HUES}, et la cinquième reprend la première. Les tokens
 * `--team-1` à `--team-4` en donnent la teinte.
 */
final class TeamHue
{
    public const int HUES = 4;

    private function __construct()
    {
    }

    public static function of(int $seed): int
    {
        return ((\max(1, $seed) - 1) % self::HUES) + 1;
    }
}
