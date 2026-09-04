<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

use App\Module\Games\Domain\Exception\InvalidBallot;

/**
 * Le bulletin d'un votant : jusqu'à trois jeux, classés (MVP-23,
 * doc/03-flow-partie.md §7).
 *
 * Le barème est celui du glossaire — 3, 2, 1 — et il se lit dans l'ordre des
 * jeux donnés, pas dans le numéro d'un emplacement d'écran : un votant qui
 * n'en désigne que deux donne 3 et 2, et le point du troisième reste au
 * vestiaire.
 *
 * doc/03-flow-partie.md §7 en demande trois : un catalogue court dont on
 * retire le sien n'en laisse pas toujours trois (doc/11-decisions.md ADR-016).
 *
 * Calcul pur : le bulletin ne connaît que des identifiants. Qui a le droit de
 * voter, et pour quels jeux, est l'affaire de `Service\CastVote`.
 */
final readonly class Ballot
{
    /** Le barème, du meilleur au troisième. */
    private const array SCALE = [3, 2, 1];

    /**
     * @param list<BallotEntry> $entries
     */
    private function __construct(private array $entries)
    {
    }

    /**
     * @param array<int, string> $gameIds les jeux par emplacement, du meilleur
     *                                    au troisième ; un emplacement laissé
     *                                    vide est absent
     */
    public static function of(array $gameIds): self
    {
        if ([] === $gameIds) {
            throw new InvalidBallot('Un bulletin sans jeu n\'a rien à dire : choisis-en au moins un.');
        }

        // Les emplacements se remplissent depuis le haut. Un trou — « 1 point »
        // rempli, « 3 points » vide — se comblerait en donnant 3 points au jeu
        // choisi pour en valoir 1 : l'écran mentirait sur ce qu'il promet.
        if (\array_keys($gameIds) !== \range(0, \count($gameIds) - 1)) {
            throw new InvalidBallot('Remplis les emplacements en partant du haut : le premier vaut 3 points.');
        }

        $gameIds = \array_values($gameIds);

        if (\count($gameIds) > \count(self::SCALE)) {
            throw new InvalidBallot(\sprintf('Un bulletin classe %d jeux au plus.', \count(self::SCALE)));
        }

        if (\count(\array_unique($gameIds)) !== \count($gameIds)) {
            throw new InvalidBallot('Le même jeu ne peut pas occuper deux places du bulletin.');
        }

        $entries = [];

        foreach ($gameIds as $index => $gameId) {
            $entries[] = new BallotEntry($gameId, $index + 1, self::SCALE[$index]);
        }

        return new self($entries);
    }

    /**
     * @return list<BallotEntry> du premier au dernier classé
     */
    public function entries(): array
    {
        return $this->entries;
    }
}
