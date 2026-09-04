<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Le dépouillement d'un scrutin (MVP-23, doc/03-flow-partie.md §7).
 *
 * Chaque bulletin donne 3 points à son premier, 2 au deuxième, 1 au
 * troisième. L'égalité se départage au nombre de premières places, puis de
 * deuxièmes — et, quand tout est encore égal, au nom du jeu.
 *
 * Ce dernier cran n'est pas dans doc/03-flow-partie.md §7, qui laisse le
 * commissaire trancher : le MVP n'a ni écran ni commande d'arbitrage, et un
 * dépouillement doit sortir deux fois pareil (doc/11-decisions.md ADR-016).
 *
 * **Une urne vide n'élit personne.** Sans cette garde, un scrutin auquel
 * personne n'a voté couronnerait le premier jeu du départage et verserait sa
 * prime pour rien.
 *
 * Calcul pur : le service lui apporte les bulletins déjà lus. Il ne rend que
 * le vainqueur — le classement complet du scrutin n'a pas d'écran au MVP.
 */
final class VoteTally
{
    private function __construct()
    {
    }

    /**
     * @param list<GameBallots> $ballots un élément par jeu soumis au vote
     */
    public static function elected(array $ballots): ?TalliedGame
    {
        $scored = \array_map(
            static fn (GameBallots $game): array => [
                'game' => $game,
                'points' => \array_sum(\array_map(static fn (int $rank): int => 4 - $rank, $game->ranks)),
                'firsts' => \count(\array_filter($game->ranks, static fn (int $rank): bool => 1 === $rank)),
                'seconds' => \count(\array_filter($game->ranks, static fn (int $rank): bool => 2 === $rank)),
            ],
            $ballots,
        );

        \usort($scored, static fn (array $a, array $b): int => [$b['points'], $b['firsts'], $b['seconds'], $a['game']->name]
            <=> [$a['points'], $a['firsts'], $a['seconds'], $b['game']->name]);

        $best = $scored[0] ?? null;

        if (null === $best || $best['points'] <= 0) {
            return null;
        }

        return new TalliedGame($best['game']->gameId, $best['game']->name, $best['points']);
    }
}
