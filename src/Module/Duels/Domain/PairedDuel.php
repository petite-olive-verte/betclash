<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Un duel tel que l'appariement le propose : deux joueurs, son rang dans la
 * file du tour, et les contraintes qu'il a fallu relâcher pour le poser
 * (doc/08-appariement-suisse.md §4).
 *
 * Il ne porte pas de jeu : depuis MVP-13b (#99), tous les duels d'un tour se
 * jouent au jeu du tour, que le desk a choisi.
 *
 * Le camp B **peut manquer** : c'est le joker de l'effectif impair (MVP-13c,
 * #123). Le joueur seul de ce tour-là ne se repose pas, il affronte le joker —
 * un duel qui prend sa place dans la file et ne compte pour rien.
 *
 * `position` est l'ordre de passage sur le terrain, de 1 à n, joker compris :
 * les duels d'un tour s'enchaînent, ils ne se jouent plus en même temps.
 */
final readonly class PairedDuel
{
    /**
     * @param list<Relaxation> $relaxations vide quand toutes les contraintes tiennent
     */
    public function __construct(
        public string $a,
        public ?string $b,
        public int $position,
        public array $relaxations = [],
    ) {
    }

    /** Le duel du joueur sans adversaire : il se joue, il ne compte pour rien. */
    public function isJoker(): bool
    {
        return null === $this->b;
    }

    public function isRematch(): bool
    {
        return \in_array(Relaxation::Rematch, $this->relaxations, true);
    }

    public function has(Relaxation $relaxation): bool
    {
        return \in_array($relaxation, $this->relaxations, true);
    }

    /**
     * Les relaxations telles que la base et la console les écrivent. La
     * conversion vit ici, avec la liste, plutôt que recopiée chez chaque
     * appelant (#133).
     *
     * @return list<string>
     */
    public function relaxationValues(): array
    {
        return \array_map(static fn (Relaxation $relaxation): string => $relaxation->value, $this->relaxations);
    }

    public function opposes(string $participantId): bool
    {
        return $this->a === $participantId || $this->b === $participantId;
    }
}
