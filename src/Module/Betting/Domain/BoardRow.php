<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Un camp tel qu'il s'affiche sur la tuile du marché : son libellé, sa
 * cagnotte, sa cote et sa part (artboard « Joueur · Marché ouvert »).
 *
 * Value object pur. Il ne sait rien de Doctrine ni de Twig : la vue lit des
 * nombres déjà calculés, elle n'en calcule aucun.
 */
final readonly class BoardRow
{
    public function __construct(
        public string $outcomeId,
        public string $label,
        public int $pool,
        public float $decimal,
        public float $share,
    ) {
    }

    /**
     * La largeur de la barre de répartition, en pour cent entiers — « 78 % des
     * jetons sont sur Alice ». En mutuel, cette information *est* la cote
     * (doc/06-paris-et-cotes.md §3).
     */
    public function percent(): int
    {
        return (int) \round($this->share * 100);
    }

    /** Un camp que personne ne tient n'a pas de cote, et la tuile le dit. */
    public function hasOdds(): bool
    {
        return $this->pool > 0;
    }
}
