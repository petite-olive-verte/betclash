<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Un duel tel que l'appariement le propose : deux joueurs, un jeu, un terrain
 * de ce jeu, et les contraintes qu'il a fallu relâcher pour le poser
 * (doc/08-appariement-suisse.md §5).
 *
 * `table` est le numéro de terrain **au sein du jeu**, de 1 à sa capacité :
 * le domaine ne connaît pas le nom des jeux, c'est l'affichage qui compose
 * l'étiquette lue par le greffier.
 */
final readonly class PairedDuel
{
    /**
     * @param list<Relaxation> $relaxations vide quand toutes les contraintes tiennent
     */
    public function __construct(
        public string $a,
        public string $b,
        public string $gameId,
        public int $table,
        public array $relaxations = [],
    ) {
    }

    public function isRematch(): bool
    {
        return \in_array(Relaxation::Rematch, $this->relaxations, true);
    }

    public function has(Relaxation $relaxation): bool
    {
        return \in_array($relaxation, $this->relaxations, true);
    }

    public function opposes(string $participantId): bool
    {
        return $this->a === $participantId || $this->b === $participantId;
    }
}
