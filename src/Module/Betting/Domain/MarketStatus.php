<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Le cycle de vie d'un marché (doc/06-paris-et-cotes.md §2).
 *
 * ```
 * open ──▶ closed ──▶ settled ──▶ voided
 *   └────────┴────────────────────▶ voided
 * ```
 *
 * Machine à états pure : elle dit d'où l'on va où, sans rien savoir du duel
 * qui la fait bouger. `settled → voided` est l'annulation après coup — un
 * match arrangé découvert le dimanche — qui passe par la commande console.
 */
enum MarketStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Settled = 'settled';
    case Voided = 'voided';

    public function peutAllerVers(self $cible): bool
    {
        return \in_array($cible, $this->suites(), true);
    }

    /**
     * @return list<self>
     */
    public function suites(): array
    {
        return match ($this) {
            self::Open => [self::Closed, self::Voided],
            self::Closed => [self::Settled, self::Voided],
            self::Settled => [self::Voided],
            self::Voided => [],
        };
    }

    /** Les mises ne vivent que tant que le marché est ouvert. */
    public function accepteLesMises(): bool
    {
        return self::Open === $this;
    }
}
