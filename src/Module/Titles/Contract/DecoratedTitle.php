<?php

declare(strict_types=1);

namespace App\Module\Titles\Contract;

use App\Module\Titles\Domain\TitleStanding;

/**
 * Un titre tel que le mur le montre (MVP-24).
 *
 * Aplati à dessein : l'écran maître ne connaît ni l'entité ni son module, il
 * ne reçoit que ce qu'il affiche (doc/01-architecture.md §3.4).
 */
final readonly class DecoratedTitle
{
    /**
     * @param list<TitleStanding> $standings vide si personne n'a mérité le titre
     */
    public function __construct(
        public string $id,
        public string $key,
        public string $label,
        public int $position,
        public bool $revealed,
        public array $standings,
    ) {
    }

    /** Un titre que personne n'a mérité se révèle quand même, et se dit. */
    public function isAwarded(): bool
    {
        return [] !== $this->standings;
    }

    public function winner(): ?TitleStanding
    {
        return $this->standings[0] ?? null;
    }
}
