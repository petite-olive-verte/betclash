<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * L'ordre du draft des capitaines (#193, artboard « Joueur · Draft
 * capitaine ») : un serpent, et le capitaine le moins bien classé choisit le
 * premier — le premier tour va du dernier au premier, le suivant revient.
 *
 * L'ordre se relit sur les équipes elles-mêmes, sans rien stocker : le
 * nombre de joueurs déjà placés dit à quel choix on en est. Le commissaire
 * peut donc placer quelqu'un à la main sans casser le draft ; une équipe
 * pleine passe son tour.
 *
 * Les équipes sont nommées par leur rang de capitaine (`Team::getSeed()`) :
 * 1 pour le capitaine le mieux classé.
 */
final class SnakeDraft
{
    private function __construct()
    {
    }

    /**
     * L'équipe qui choisit maintenant, ou `null` quand toutes sont pleines.
     *
     * @param array<int, int> $members rang du capitaine => joueurs de l'équipe, capitaine compris
     */
    public static function nextSeed(array $members, int $maxSize): ?int
    {
        $seeds = \array_keys($members);
        \rsort($seeds);
        $teams = \count($seeds);

        if (0 === $teams) {
            return null;
        }

        $pick = self::pickNumber($members) - 1;

        // Au plus un tour complet de serpent : au-delà, toutes ont passé.
        for ($step = 0; $step < 2 * $teams; ++$step) {
            $at = $pick + $step;
            $round = \intdiv($at, $teams);
            $order = 0 === $round % 2 ? $seeds : \array_reverse($seeds);
            $seed = $order[$at % $teams];

            if ($members[$seed] < $maxSize) {
                return $seed;
            }
        }

        return null;
    }

    /**
     * Le numéro du choix en cours, à partir de 1 : les joueurs déjà placés,
     * capitaines exclus, plus un.
     *
     * @param array<int, int> $members
     */
    public static function pickNumber(array $members): int
    {
        return \array_sum($members) - \count($members) + 1;
    }
}
