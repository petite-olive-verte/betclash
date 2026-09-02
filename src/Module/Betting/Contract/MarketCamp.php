<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

/**
 * Un camp d'un marché tel que l'écran maître le projette (MVP-18, artboards
 * « Maître · Grille du tour » et « Maître · Duel en cours »).
 *
 * C'est le pendant public de `Domain\BoardRow` : les mêmes nombres, mais
 * franchissant la frontière de Betting, donc plats et sans méthode de calcul
 * (doc/01-architecture.md §3.4).
 */
final readonly class MarketCamp
{
    public function __construct(
        public string $outcomeId,
        public string $label,
        public int $pool,
        public float $decimal,
        public int $percent,
    ) {
    }

    /** Un camp que personne ne tient n'a pas de cote, et le mur affiche « — ». */
    public function hasOdds(): bool
    {
        return $this->pool > 0;
    }
}
