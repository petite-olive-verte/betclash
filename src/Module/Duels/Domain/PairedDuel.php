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
 * Le camp B ne manque que dans le cercle brut, où l'effectif impair laisse une
 * place vide : `PlayerRoundRobin::round()` la pourvoit en **nommant** un joueur
 * de la partie pour tenir le joker (#135). Le duel qui en sort a deux camps
 * comme un autre, et `joker` dit lequel des deux le tient — c'est cette marque
 * qui décide de qui marque des points.
 *
 * `position` est l'ordre de passage sur le terrain, de 1 à n, joker compris :
 * les duels d'un tour s'enchaînent, ils ne se jouent plus en même temps.
 */
final readonly class PairedDuel
{
    /**
     * @param list<Relaxation> $relaxations vide quand toutes les contraintes tiennent
     * @param ?string          $joker       celui des deux camps qui tient le joker, nul pour un duel ordinaire
     */
    public function __construct(
        public string $a,
        public ?string $b,
        public int $position,
        public array $relaxations = [],
        public ?string $joker = null,
    ) {
    }

    /** Un des deux camps tient-il le joker ? */
    public function isJoker(): bool
    {
        return null !== $this->joker;
    }

    /**
     * Ce camp-là tient-il le joker ? L'aperçu du desk le demande pour poser la
     * mention à côté du bon pseudo, plutôt que de comparer des identifiants
     * dans un gabarit (doc/01-architecture.md §3.3).
     */
    public function holdsJoker(?string $participantId): bool
    {
        return null !== $this->joker && $participantId === $this->joker;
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
