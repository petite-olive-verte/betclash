<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Le classement des parieurs : le net des paris, rangé (MVP-17,
 * doc/02-base-de-donnees.md §10).
 *
 * N'y figure que **qui a parié**. La requête de référence groupe le livre de
 * comptes sans jointure sur les participants, et doc/03-flow-partie.md §8 le
 * confirme en creux — « un participant absent d'un classement (aucun pari)
 * prend le rang `dernier + 1` » : absent, donc, et non présent à zéro.
 *
 * Calcul pur : il ne reçoit que des identifiants et des nombres, le service
 * qui l'appelle ayant déjà lu le livre (doc/01-architecture.md §3.3).
 */
final class BettorRanking
{
    private function __construct()
    {
    }

    /**
     * @param array<string, int> $nets identifiant du parieur => net de ses paris
     *
     * @return list<BettorRow> du plus gagnant au plus perdant
     */
    public static function of(array $nets): array
    {
        // À net égal, l'identifiant tranche : le classement doit sortir deux
        // fois pareil, sans quoi les lignes s'échangeraient à chaque poussée
        // du canal `ranking`. C'est la règle de `Duels\Domain\IndividualRanking`.
        \uksort($nets, static fn (string $a, string $b): int => [$nets[$b], $a] <=> [$nets[$a], $b]);

        $rows = [];
        $rank = 0;
        $previous = null;
        $index = 0;

        foreach ($nets as $participantId => $net) {
            if ($net !== $previous) {
                $rank = $index + 1;
            }

            $rows[] = new BettorRow($participantId, $rank, $net);
            $previous = $net;
            ++$index;
        }

        return $rows;
    }
}
