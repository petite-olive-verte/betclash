<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le cycle de vie d'un duel (doc/03-flow-partie.md §3).
 *
 * ```
 * announced ──▶ running ──▶ settled
 *     │             └──────────┐
 *     └──────────────────────▶ cancelled ◀── settled (annulation après coup)
 * ```
 *
 * L'état `joker` a disparu avec #135 : un duel joker se joue, se saisit et se
 * règle comme un autre, et c'est `duel_duel.joker_side` qui dit lequel de ses
 * deux camps tient le joker.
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

    /**
     * Les duels qui restent à jouer : ni réglés, ni annulés.
     *
     * Ce sont ceux qu'une clôture de phase ou un forfait emporte, et ceux que
     * le desk propose d'arrêter. La liste vit ici plutôt que recopiée dans
     * chaque requête : elle est la définition d'« en suspens ».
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
            // Le match arrangé découvert le dimanche : rare, et par commande
            // console (doc/13-tickets.md §1).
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

    /**
     * La clé de l'icône de l'état, toujours suivie de son libellé : dehors, au
     * soleil, une icône seule ne se lit pas (#149, #165).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Announced => 'pending',
            self::Running => 'live',
            self::Settled => 'done',
            self::Cancelled => 'cancelled',
        };
    }
}
