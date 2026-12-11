<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Le dépouillement du vote du slogan (#280), sans base.
 *
 * 3 points pour une première place, 2 pour une deuxième, 1 pour une
 * troisième. Départage : le plus de premières places, puis le plus de
 * deuxièmes (décision d'Oli, épique #275). Deux slogans que rien ne sépare
 * partagent leur rang ; le rang d'équipe ne fixe que l'ordre d'affichage.
 */
final class SloganTally
{
    private function __construct()
    {
    }

    /**
     * @param list<SloganBallots> $slogans un élément par slogan au scrutin
     *
     * @return list<TalliedSlogan> du premier au dernier
     */
    public static function rank(array $slogans): array
    {
        $scored = \array_map(
            static fn (SloganBallots $slogan): TalliedSlogan => new TalliedSlogan(
                $slogan->teamId,
                $slogan->teamName,
                $slogan->seed,
                $slogan->slogan,
                \array_sum(\array_map(static fn (int $rank): int => SloganBallot::SCALE[$rank - 1], $slogan->ranks)),
                \count(\array_filter($slogan->ranks, static fn (int $rank): bool => 1 === $rank)),
                \count(\array_filter($slogan->ranks, static fn (int $rank): bool => 2 === $rank)),
                0,
            ),
            $slogans,
        );

        \usort($scored, static fn (TalliedSlogan $a, TalliedSlogan $b): int => [$b->points, $b->firsts, $b->seconds, $a->seed]
            <=> [$a->points, $a->firsts, $a->seconds, $b->seed]);

        $ranked = [];
        $previous = null;

        foreach ($scored as $index => $slogan) {
            $rank = null !== $previous && $previous->ties($slogan) ? $previous->rank : $index + 1;
            $previous = $slogan->at($rank);
            $ranked[] = $previous;
        }

        return $ranked;
    }
}
