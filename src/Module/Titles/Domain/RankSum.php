<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Le champion absolu : la plus petite somme des rangs obtenus dans les quatre
 * autres classements (MVP-24, doc/03-flow-partie.md §8).
 *
 * Calcul pur : il ne reçoit que des identifiants et des rangs, le service
 * appelant ayant déjà lu les quatre classements (doc/01-architecture.md §3.3).
 *
 * Les quatre classements sont nommés un par un plutôt que passés en liste :
 * doc/03 §8 les nomme, le départage se fait sur l'individuel, et l'équipe ne
 * se traite pas comme les trois autres. Un ordre implicite dans un tableau
 * cacherait ces trois faits.
 */
final class RankSum
{
    private function __construct()
    {
    }

    /**
     * @param list<string>       $population participants candidats au titre
     * @param array<string, int> $individual rang au classement individuel, par participant
     * @param array<string, int> $team       rang de l'équipe du participant
     * @param array<string, int> $bettors    rang au classement des parieurs
     * @param array<string, int> $creators   rang au classement des créateurs
     *
     * @return list<RankSumRow> du meilleur cumul au moins bon
     */
    public static function of(
        array $population,
        array $individual,
        array $team,
        array $bettors,
        array $creators,
    ): array {
        $rankings = [
            self::project($individual, $population),
            // Le classement par équipe n'est **pas** re-rangé. Les trois autres
            // rangent des personnes, et retirer un spectateur y laisse un trou
            // qu'il faut refermer ; celui-ci range des équipes, où il n'y a
            // aucun non-candidat à retirer. Le re-ranger par personne étalerait
            // quatre équipes sur 1 · 7 · 13 · 19 avec des équipes de six, et le
            // mur annoncerait « équipe 7 » là où la salle en compte quatre —
            // alors que doc/03-flow-partie.md §8 demande « le rang dans le
            // classement par équipe ».
            self::restrict($team, $population),
            self::project($bettors, $population),
            self::project($creators, $population),
        ];

        $totals = [];
        $ranks = [];

        // Le rang de celui qui manque à un classement : le dernier rang
        // **attribué**, plus un. La plus grande valeur de rang, donc, et non le
        // nombre de lignes — trois parieurs ex æquo à 1 laissent le suivant à 2.
        $absent = \array_map(
            static fn (array $ranking): int => (0 === \count($ranking) ? 0 : \max($ranking)) + 1,
            $rankings,
        );

        foreach ($population as $participantId) {
            $ranks[$participantId] = \array_map(
                static fn (array $ranking, int $missing): int => $ranking[$participantId] ?? $missing,
                $rankings,
                $absent,
            );
            $totals[$participantId] = \array_sum($ranks[$participantId]);
        }

        // Somme, puis meilleur rang individuel — le premier des quatre
        // classements (doc/03-flow-partie.md §8). L'identifiant ferme la marche :
        // la doc s'arrête au rang individuel, qui peut être partagé lui aussi, et
        // le classement doit sortir deux fois pareil.
        \uksort(
            $totals,
            static fn (string $a, string $b): int => [$totals[$a], $ranks[$a][0], $a] <=> [$totals[$b], $ranks[$b][0], $b],
        );

        // Deux joueurs que ni la somme ni le meilleur rang individuel ne
        // départage sont vraiment à égalité : ils partagent le rang, et le
        // suivant reprend le compte — comme dans les quatre classements dont
        // celui-ci est fait. L'identifiant a rangé les lignes, mais il n'a pas
        // le droit de couronner : un départage que la salle ne peut pas voir
        // n'en est pas un.
        $rows = [];
        $rank = 0;
        $previous = null;
        $index = 0;

        foreach ($totals as $participantId => $total) {
            $decided = [$total, $ranks[$participantId][0]];

            if ($decided !== $previous) {
                $rank = $index + 1;
            }

            $rows[] = new RankSumRow($participantId, $rank, $total, $ranks[$participantId]);
            $previous = $decided;
            ++$index;
        }

        return $rows;
    }

    /**
     * Un classement de personnes restreint à la population du titre, puis
     * re-rangé.
     *
     * Sans cette projection on additionnerait des rangs venus de populations
     * différentes : le classement des parieurs contient les spectateurs, qui
     * ne sont candidats à rien, et chacun d'eux repousserait d'un rang tous les
     * joueurs placés derrière lui. Les ex æquo d'origine restent partagés, et
     * celui qui les suit reprend le compte — la forme 1 · 2 · 2 · 4 des quatre
     * classements.
     *
     * @param array<string, int> $ranking
     * @param list<string>       $population
     *
     * @return array<string, int>
     */
    private static function project(array $ranking, array $population): array
    {
        $kept = self::restrict($ranking, $population);

        \uasort($kept, static fn (int $a, int $b): int => $a <=> $b);

        $projected = [];
        $rank = 0;
        $previous = null;
        $index = 0;

        foreach ($kept as $participantId => $original) {
            if ($original !== $previous) {
                $rank = $index + 1;
            }

            $projected[$participantId] = $rank;
            $previous = $original;
            ++$index;
        }

        return $projected;
    }

    /**
     * Les seuls candidats au titre, sans toucher à leurs rangs.
     *
     * @param array<string, int> $ranking
     * @param list<string>       $population
     *
     * @return array<string, int>
     */
    private static function restrict(array $ranking, array $population): array
    {
        return \array_intersect_key($ranking, \array_flip($population));
    }
}
