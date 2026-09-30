<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * L'horloge des tests qui parlent du jour et de la nuit (#139).
 *
 * L'instant est **statique** à dessein, comme le registre de `SpyHub` : le
 * client de test redémarre le noyau entre deux requêtes, et une horloge posée
 * sur l'instance repartirait à sa valeur de départ à la requête suivante.
 *
 * Elle ne se substitue qu'au `clock` de `ScreenTheme`, et pas à celui du
 * conteneur : `uri_signer` s'en sert pour les liens de reprise, et le figer en
 * octobre 2026 les ferait tous expirer.
 */
final class SteerableClock implements \Psr\Clock\ClockInterface
{
    /** L'heure de la salle par défaut : un samedi après-midi, en plein jour. */
    private const string NOON = '2026-10-10 14:00:00';

    private static string $instant = self::NOON;

    public static function at(string $instant): void
    {
        self::$instant = $instant;
    }

    public static function forget(): void
    {
        self::$instant = self::NOON;
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::$instant, new \DateTimeZone('Europe/Paris'));
    }
}
