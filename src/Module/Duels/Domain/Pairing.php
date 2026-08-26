<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le tour proposé par l'appariement (doc/08-appariement-suisse.md §5) : les
 * duels, le bye s'il y en a un, et les avertissements que le commissaire lit
 * avant de publier.
 */
final readonly class Pairing
{
    /**
     * @param list<PairedDuel> $duels
     * @param list<string>     $warnings phrases lisibles, en français, pour l'écran de génération
     */
    public function __construct(
        public array $duels,
        public ?string $bye = null,
        public array $warnings = [],
    ) {
    }

    /** Tout tient : aucune contrainte relâchée, rien à signaler. */
    public function isClean(): bool
    {
        return [] === $this->warnings;
    }

    /**
     * Combien de duels par contrainte relâchée.
     *
     * @return array<string, int>
     */
    public function relaxationCounts(): array
    {
        $counts = [];
        foreach ($this->duels as $duel) {
            foreach ($duel->relaxations as $relaxation) {
                $counts[$relaxation->value] = ($counts[$relaxation->value] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** Le duel d'un joueur dans ce tour, s'il en a un. */
    public function duelOf(string $participantId): ?PairedDuel
    {
        foreach ($this->duels as $duel) {
            if ($duel->opposes($participantId)) {
                return $duel;
            }
        }

        return null;
    }
}
