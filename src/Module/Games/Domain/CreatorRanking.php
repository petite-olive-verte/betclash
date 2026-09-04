<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Le classement des créateurs : les points 3·2·1 cumulés par parrain, sur
 * tous les scrutins (MVP-23, doc/03-flow-partie.md §8).
 *
 * N'y figure que **qui a reçu une voix** — le service groupe les bulletins,
 * et un jeu que personne n'a classé n'apporte pas son parrain à zéro. C'est
 * la règle du classement des parieurs, et doc/03-flow-partie.md §8 la
 * confirme en creux : un participant absent d'un classement prend le rang
 * `dernier + 1` au moment des titres.
 *
 * Calcul pur : le rangement ne reçoit que des identifiants et des nombres
 * (doc/01-architecture.md §3.3).
 */
final class CreatorRanking
{
    private function __construct()
    {
    }

    /**
     * @param array<string, int> $points identifiant du parrain => points cumulés
     *
     * @return list<CreatorRow> du plus voté au moins voté
     */
    public static function of(array $points): array
    {
        // À points égaux, l'identifiant tranche : le classement doit sortir
        // deux fois pareil d'une poussée à l'autre.
        \uksort($points, static fn (string $a, string $b): int => [$points[$b], $a] <=> [$points[$a], $b]);

        $rows = [];
        $rank = 0;
        $previous = null;
        $index = 0;

        foreach ($points as $participantId => $total) {
            if ($total !== $previous) {
                $rank = $index + 1;
            }

            $rows[] = new CreatorRow($participantId, $rank, $total);
            $previous = $total;
            ++$index;
        }

        return $rows;
    }
}
