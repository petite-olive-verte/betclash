<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Les phases sont strictement séquentielles : une seule est active à la fois.
 */
enum PhaseStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Closed = 'closed';

    public function canGoTo(self $target): bool
    {
        return \in_array($target, $this->nextStatuses(), true);
    }

    /**
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Pending => [self::Active],
            self::Active => [self::Closed],
            self::Closed => [],
        };
    }

    /** Ce que le commissaire lit en face du libellé de la phase. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'À venir',
            self::Active => 'En cours',
            self::Closed => 'Terminée',
        };
    }
}
