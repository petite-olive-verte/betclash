<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le tour proposé par l'appariement (doc/08-appariement-suisse.md §5) : les
 * duels dans leur ordre de passage, et les avertissements que le commissaire
 * lit avant de publier.
 *
 * Le joker n'est pas à part : c'est un duel de la liste, à camp B nul, avec sa
 * position (MVP-13c, #123). L'ancien exempt, lui, vivait hors de la file.
 */
final readonly class Pairing
{
    /**
     * @param list<PairedDuel> $duels
     * @param list<string>     $warnings phrases lisibles, en français, pour l'écran de génération
     */
    public function __construct(
        public array $duels,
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
        return self::countRelaxations($this->duels);
    }

    /**
     * Le même compte, sur des duels qu'aucun tour ne porte encore :
     * l'appariement compte ce qu'il vient de marquer pour en tirer ses phrases,
     * avant d'avoir un `Pairing` à interroger (#133).
     *
     * @param list<PairedDuel> $duels
     *
     * @return array<string, int>
     */
    public static function countRelaxations(array $duels): array
    {
        $counts = [];
        foreach ($duels as $duel) {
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
