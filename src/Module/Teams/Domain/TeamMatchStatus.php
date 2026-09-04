<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Le cycle de vie d'un match d'équipe (doc/03-flow-partie.md §6 : « même
 * machine à états que le duel »).
 *
 * ```
 * announced ──▶ running ──▶ settled
 *     │             └──────────┐
 *     └──────────────────────▶ cancelled ◀── settled (annulation après coup)
 * ```
 *
 * Pas d'exempt : le round robin fait jouer tout le monde contre tout le
 * monde, personne n'attend son tour sans adversaire. Pas de `betting_open`
 * non plus, pour la raison du §3 : l'état du marché appartient à Betting, et
 * l'écran compose les deux.
 */
enum TeamMatchStatus: string
{
    case Announced = 'announced';
    case Running = 'running';
    case Settled = 'settled';
    case Cancelled = 'cancelled';

    /**
     * Les matchs qui restent à jouer. Ce sont ceux qu'une clôture de phase
     * emporte, et ceux dont le desk annonce le remboursement.
     *
     * @return list<self>
     */
    public static function pending(): array
    {
        return [self::Announced, self::Running];
    }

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
            // L'annulation après coup, par commande console
            // (doc/13-tickets.md §1).
            self::Settled => [self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Announced => 'À venir',
            self::Running => 'En cours',
            self::Settled => 'Terminé',
            self::Cancelled => 'Annulé',
        };
    }
}
