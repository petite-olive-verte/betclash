<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le cycle de vie d'un duel (doc/03-flow-partie.md §3).
 *
 * ```
 * announced ──▶ running ──▶ settled
 *     │             └──────────┐
 *     ├──────────────────────▶ cancelled ◀── settled (annulation après coup)
 *     └──▶ bye
 * ```
 *
 * `betting_open` n'en fait pas partie, et c'est une décision du §3 : l'état du
 * marché appartient à Betting, et l'écran compose les deux.
 */
enum DuelStatus: string
{
    case Announced = 'announced';
    case Running = 'running';
    case Settled = 'settled';
    case Cancelled = 'cancelled';
    case Bye = 'bye';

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
            self::Announced => [self::Running, self::Cancelled],
            self::Running => [self::Settled, self::Cancelled],
            // Le match arrangé découvert le dimanche : rare, et par commande
            // console (doc/13-tickets.md §1).
            self::Settled => [self::Cancelled],
            self::Cancelled, self::Bye => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Announced => 'À venir',
            self::Running => 'En cours',
            self::Settled => 'Terminé',
            self::Cancelled => 'Annulé',
            self::Bye => 'Exempt',
        };
    }
}
