<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidDuel;

/**
 * Ce qu'un duel réglé laisse au classement (MVP-15) : deux joueurs, un
 * vainqueur, des manches et des points.
 *
 * Value object pur : les joueurs ne sont que des identifiants, comme dans
 * `RankingRow`. Le classement n'a pas besoin d'entités pour additionner, et
 * `Domain/` n'importe pas Doctrine (doc/01-architecture.md §3.3).
 *
 * La forme est celle du verdict : vainqueur d'abord. Il n'y a pas de duel nul
 * — le format se joue en manches gagnantes — donc pas de troisième cas à
 * traiter dans le calcul.
 *
 * Un duel **joker** s'y range comme un autre, à ceci près qu'il nomme celui de
 * ses deux joueurs qui tenait le joker : le résultat devient alors asymétrique,
 * et le classement n'en crédite qu'un seul camp (#135).
 */
final readonly class DuelOutcome
{
    public function __construct(
        public string $winnerId,
        public string $loserId,
        public int $winnerLegs,
        public int $loserLegs,
        public int $winnerPoints,
        public int $loserPoints,
        /**
         * Celui des deux qui tenait le joker, quand c'était un duel joker
         * (#135) : il n'en tire ni point, ni victoire, ni manche, et le duel
         * n'entre pas à son Buchholz.
         */
        public ?string $jokerId = null,
    ) {
        if ('' === $winnerId || '' === $loserId) {
            throw new InvalidDuel('Un duel réglé nomme ses deux joueurs.');
        }

        if ($winnerId === $loserId) {
            throw new InvalidDuel('Un duel oppose deux joueurs, pas un joueur à lui-même.');
        }

        if (null !== $jokerId && $jokerId !== $winnerId && $jokerId !== $loserId) {
            throw new InvalidDuel('Le joker d\'un duel est un de ses deux joueurs.');
        }

        if ($winnerLegs <= $loserLegs) {
            throw new InvalidDuel(\sprintf('Un vainqueur mène au nombre de manches, et celui-ci est mené %d–%d.', $winnerLegs, $loserLegs));
        }
    }
}
