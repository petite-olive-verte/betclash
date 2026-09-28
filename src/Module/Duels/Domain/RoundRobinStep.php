<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Games\Contract\CatalogueEntry;

/**
 * Où en est le round-robin d'un jeu (MVP-13c, #123) : le jeu, le rang du
 * prochain tour dedans, et combien il en compte.
 *
 * C'est ce que le desk lit avant de générer — « tour 2 sur 3 · Molkky » — et ce
 * qui dit à l'appariement quel tour du cercle tirer. Le rang est le nombre de
 * tours déjà publiés sur ce jeu : rien ne se garde en base, tout se recompte.
 */
final readonly class RoundRobinStep
{
    public function __construct(
        public CatalogueEntry $game,
        public int $index,
        public int $total,
    ) {
    }

    /** Le rang du prochain tour dans le round-robin, à partir de 1. */
    public function number(): int
    {
        return $this->index + 1;
    }

    /** Combien de tours restent à publier sur ce jeu, celui-ci compris. */
    public function left(): int
    {
        return $this->total - $this->index;
    }

    /** Ce tour-ci ferme le round-robin : le jeu suivant s'ouvre après. */
    public function isLast(): bool
    {
        return $this->number() >= $this->total;
    }
}
