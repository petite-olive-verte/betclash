<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Un jeu du catalogue tel que les autres modules ont le droit de le lire : son
 * identifiant, son nom, et sa règle.
 *
 * La règle entre pour « ton duel » (#184) : le joueur la relit avant d'aller
 * à sa table. Le tour, lui, n'en fait rien. Ni matériel, ni parrain, et plus de
 * capacité en terrains depuis MVP-13b (#99).
 */
final readonly class CatalogueEntry
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $rules = '',
        public string $winCondition = '',
        /** Comment le jeu se gagne (#276). */
        public ScoringMode $scoring = ScoringMode::Legs,
        /** Si ses matchs ouvrent un marché (#276). */
        public bool $opensBets = true,
    ) {
    }
}
