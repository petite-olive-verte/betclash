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

    /**
     * Le classement des duels a-t-il rangé deux totaux égaux (#256) ? C'est
     * le départage du champion absolu (doc/03-flow-partie.md §8) : deux
     * lignes au même total et à des rangs différents. Au même total et au même
     * rang, les duels n'ont rien tranché, et le tableau ne doit pas le dire.
     */
    public function isTiebrokenByDuels(): bool
    {
        $ranksByTotal = [];

        foreach ($this->standings as $standing) {
            if (null !== $standing->total) {
                $ranksByTotal[$standing->total][$standing->rank] = true;
            }
        }

        foreach ($ranksByTotal as $ranks) {
            if (\count($ranks) > 1) {
                return true;
            }
        }

        return false;
    }
}
