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
            self::Open => [self::Closed, self::Voided],
            self::Closed => [self::Settled, self::Voided],
            self::Settled => [self::Voided],
            self::Voided => [],
        };
    }

    /**
     * Ce que le badge annonce en haut de la page marché (MVP-11, artboards
     * « Joueur · Marché ouvert », « ...fermé », « ...réglé »).
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Paris ouverts',
            self::Closed => 'En cours',
            self::Settled => 'Terminé',
            self::Voided => 'Remboursé',
        };
    }

    /** Les mises ne vivent que tant que le marché est ouvert. */
    public function acceptsBets(): bool
    {
        return self::Open === $this;
    }
}
