<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidSloganVote;

/**
 * Un bulletin du vote du slogan (#280) : les slogans classés 3 · 2 · 1, comme
 * le bulletin du meilleur jeu.
 *
 * Il est **complet** : un votant classe autant de slogans qu'il y en a pour lui
 * au scrutin, trois au plus. Avec quatre équipes, un membre classe les trois
 * autres ; un bulletin à un seul slogan laisserait les autres à zéro sans
 * que le votant l'ait voulu.
 */
final readonly class SloganBallot
{
    /** Le barème, du meilleur au troisième. */
    public const array SCALE = [3, 2, 1];

    /**
     * @param list<string> $teamIds les équipes, du meilleur slogan au moins bon
     */
    private function __construct(public array $teamIds)
    {
    }

    /**
     * @param array<int, string> $teamIds les équipes choisies par emplacement ; un emplacement vide est absent
     * @param list<string>       $votable les équipes que ce votant peut classer
     *
     * @throws InvalidSloganVote un trou, un doublon, une équipe hors scrutin, un bulletin incomplet
     */
    public static function of(array $teamIds, array $votable): self
    {
        $expected = self::expectedFor(\count($votable));

        if (\array_keys($teamIds) !== \range(0, \count($teamIds) - 1) && [] !== $teamIds) {
            throw new InvalidSloganVote('Remplis les emplacements en partant du haut : le premier vaut 3 points.');
        }

        $teamIds = \array_values($teamIds);

        if (\count(\array_unique($teamIds)) !== \count($teamIds)) {
            throw new InvalidSloganVote('Le même slogan ne peut pas occuper deux places du bulletin.');
        }

        foreach ($teamIds as $teamId) {
            if (!\in_array($teamId, $votable, true)) {
                throw new InvalidSloganVote('Ce slogan n\'est pas à ce scrutin.');
            }
        }

        if (\count($teamIds) !== $expected) {
            throw new InvalidSloganVote(1 === $expected ? 'Choisis le slogan.' : \sprintf('Classe les %d slogans, du meilleur au moins bon.', $expected));
        }

        return new self($teamIds);
    }

    /** Combien de slogans un bulletin complet classe, pour tant de slogans en lice. */
    public static function expectedFor(int $votable): int
    {
        return \min(\count(self::SCALE), $votable);
    }
}
