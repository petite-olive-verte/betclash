<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use Random\Randomizer;

/**
 * « Répartir au hasard » (#295) : les joueurs sans équipe vont, un par un et
 * dans un ordre tiré au sort, dans l'une des équipes les plus petites du
 * moment, elle aussi tirée au sort. Les effectifs finissent donc à un joueur
 * près, quand il y a de quoi combler l'écart ; sinon, les plus petites se
 * rapprochent des autres sans qu'aucune grande ne grossisse.
 *
 * Pur : des identifiants entrent, une place par joueur sort. Le hasard vient
 * d'un `Randomizer` passé par l'appelant, que les tests sèment.
 */
final class TeamSpread
{
    /**
     * @param array<string, int> $sizes   l'effectif de chaque équipe, par identifiant
     * @param list<string>       $players les joueurs à placer
     *
     * @return array<string, string> l'équipe de chaque joueur placé
     */
    public static function of(array $sizes, array $players, Randomizer $random): array
    {
        $placed = [];

        if ([] === $sizes) {
            return $placed;
        }

        /** @var list<string> $order */
        $order = $random->shuffleArray($players);

        foreach ($order as $player) {
            $smallest = \min($sizes);
            $candidates = \array_keys(\array_filter($sizes, static fn (int $size): bool => $size === $smallest));
            $team = $candidates[$random->getInt(0, \count($candidates) - 1)];

            $placed[$player] = $team;
            ++$sizes[$team];
        }

        return $placed;
    }
}
