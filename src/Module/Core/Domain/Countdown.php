<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le texte du compte à rebours avant le lancement (#184, artboard « Joueur ·
 * Lobby », composant `Countdown` du design system).
 *
 * `assets/controllers/countdown_controller.js` refait le même calcul chaque
 * seconde. Le serveur rend le premier texte pour qu'un téléphone sans script
 * lise quand même une durée, et les deux doivent dire la même chose.
 */
final class Countdown
{
    private function __construct()
    {
    }

    /** Rien quand l'heure est passée : c'est le commissaire qui lance, pas la pendule. */
    public static function label(\DateTimeImmutable $now, \DateTimeImmutable $target): ?string
    {
        $left = $target->getTimestamp() - $now->getTimestamp();

        if ($left <= 0) {
            return null;
        }

        $days = \intdiv($left, 86400);
        $hours = \intdiv($left % 86400, 3600);
        $minutes = \intdiv($left % 3600, 60);

        if ($days > 0) {
            return \sprintf('%d j %d h', $days, $hours);
        }

        if ($hours > 0) {
            return \sprintf('%d h %02d', $hours, $minutes);
        }

        return \sprintf('%d min %02d s', $minutes, $left % 60);
    }
}
