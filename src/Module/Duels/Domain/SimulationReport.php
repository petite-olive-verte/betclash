<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Ce qu'une édition simulée a produit (doc/08-appariement-suisse.md §7) : les
 * tours appariés, le classement final, et surtout la liste des invariants
 * cassés — celle qui doit rester vide.
 */
final readonly class SimulationReport
{
    /**
     * @param list<SimulatedRound> $rounds     un tour joué par tour de l'édition, dans l'ordre
     * @param list<Standing>       $standings  le classement final, du premier au dernier
     * @param list<string>         $violations les contraintes cassées sans relaxation déclarée
     */
    public function __construct(
        public array $rounds,
        public array $standings,
        public array $violations,
    ) {
    }

    /**
     * Tous les duels de l'édition, tours confondus.
     *
     * @return list<PairedDuel>
     */
    public function duels(): array
    {
        return \array_merge(...\array_map(static fn (SimulatedRound $round): array => $round->pairing->duels, $this->rounds));
    }

    /**
     * Les byes distribués, dans l'ordre des tours.
     *
     * @return list<string>
     */
    public function byes(): array
    {
        $byes = [];
        foreach ($this->rounds as $round) {
            if (null !== $round->pairing->bye) {
                $byes[] = $round->pairing->bye;
            }
        }

        return $byes;
    }

    /**
     * Combien de duels ont demandé chaque relaxation, sur l'édition entière.
     *
     * @return array<string, int>
     */
    public function relaxationCounts(): array
    {
        $counts = [];
        foreach ($this->rounds as $round) {
            foreach ($round->pairing->relaxationCounts() as $relaxation => $duels) {
                $counts[$relaxation] = ($counts[$relaxation] ?? 0) + $duels;
            }
        }

        return $counts;
    }

    /**
     * Les avertissements de chaque tour, préfixés de son numéro — la phrase que
     * le commissaire lit avant de publier.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $warnings = [];
        foreach ($this->rounds as $round) {
            foreach ($round->pairing->warnings as $warning) {
                $warnings[] = \sprintf('Tour %d : %s', $round->number, $warning);
            }
        }

        return $warnings;
    }

    /** Aucune contrainte cassée en douce. */
    public function isSound(): bool
    {
        return [] === $this->violations;
    }
}
