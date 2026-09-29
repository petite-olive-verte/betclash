<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Chaque équipe affronte toutes les autres, une fois (doc/12-glossaire.md,
 * doc/03-flow-partie.md §6).
 *
 * La **méthode du cercle**, et non un produit croisé : on fige la première
 * équipe, on apparie les extrémités vers le centre, et on fait tourner les
 * autres d'un cran à chaque tour. C'est ce que le §6 demande — « ordonnés
 * pour que chaque équipe joue à intervalles réguliers » — et ce qu'un
 * `foreach` imbriqué trahirait : il ferait enchaîner trois matchs à la
 * première équipe pendant que la dernière attend le troisième.
 *
 * Les tours du cercle sortent **aplatis**, dans l'ordre de passage. Deux
 * matchs d'un même tour n'ont aucune équipe en commun, donc l'aplatissement
 * ne colle jamais deux matchs de suite à la même équipe *à l'intérieur* d'un
 * tour ; à la charnière entre deux tours, c'est inévitable — à quatre
 * équipes, deux matchs pris dans des tours différents partagent toujours
 * exactement une équipe.
 *
 * Un effectif impair reçoit une équipe fantôme : celle qui l'affronte se
 * repose ce tour-là, et son match est simplement omis.
 */
final class RoundRobin
{
    /** L'équipe fantôme d'un effectif impair : personne ne la rencontre. */
    private const string BYE = "\0bye";

    private function __construct()
    {
    }

    /**
     * @param list<string> $teamIds les équipes, dans l'ordre de leur rang
     *
     * @return list<TeamPairing> tous les matchs, dans leur ordre de passage
     */
    public static function of(array $teamIds): array
    {
        if (\count($teamIds) < 2) {
            return [];
        }

        $circle = $teamIds;

        if (0 !== \count($circle) % 2) {
            $circle[] = self::BYE;
        }

        $size = \count($circle);
        $matches = [];

        for ($round = 0; $round < $size - 1; ++$round) {
            for ($seat = 0; $seat < \intdiv($size, 2); ++$seat) {
                $a = $circle[$seat];
                $b = $circle[$size - 1 - $seat];

                if (self::BYE === $a || self::BYE === $b) {
                    continue;
                }

                $matches[] = new TeamPairing(\count($matches) + 1, $a, $b);
            }

            $circle = self::rotate($circle);
        }

        return $matches;
    }

    /**
     * Combien de matchs ce nombre d'équipes donnera, sans les connaître.
     *
     * Le desk l'annonce au commissaire **avant** la pose : le nombre d'équipes
     * se déduisant de la taille qu'il choisit, il doit pouvoir lire ce que ce
     * choix coûte en temps de dimanche (#137). Chacune rencontre toutes les
     * autres une fois, donc N(N−1)/2.
     */
    public static function matchCount(int $teams): int
    {
        if ($teams < 2) {
            return 0;
        }

        return \intdiv($teams * ($teams - 1), 2);
    }

    /**
     * La première place ne bouge pas ; les autres tournent d'un cran. C'est
     * tout le mécanisme du cercle.
     *
     * @param list<string> $circle
     *
     * @return list<string>
     */
    private static function rotate(array $circle): array
    {
        $fixed = \array_shift($circle);
        $last = \array_pop($circle);

        \assert(null !== $fixed && null !== $last);

        return [$fixed, $last, ...$circle];
    }
}
