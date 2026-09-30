<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Le cycle de vie d'un tour (doc/02-base-de-donnees.md §4).
 *
 * ```
 * pending ──▶ published ──▶ running ──▶ closed
 * ```
 *
 * Le MVP ne fabrique pas de tour `pending` : le commissaire génère un aperçu,
 * puis publie — le tour naît donc `published`. L'état est gardé parce que
 * l'activation de la phase `duels` créera les cinq tours d'avance
 * (doc/03-flow-partie.md §2), et qu'ajouter une valeur d'énumération après
 * coup se paie d'une migration.
 */
enum RoundStatus: string
{
    case Pending = 'pending';
    case Published = 'published';
    case Running = 'running';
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
            self::Pending => [self::Published],
            self::Published => [self::Running, self::Closed],
            self::Running => [self::Closed],
            self::Closed => [],
        };
    }

    /** Ce que le desk lit en face du numéro du tour. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'À générer',
            self::Published => 'Publié',
            self::Running => 'En cours',
            self::Closed => 'Terminé',
        };
    }

    /**
     * Le glyphe de l'état, toujours suivi de son libellé : dehors, au soleil,
     * un glyphe seul ne se lit pas (#149, doc/14-design-brief.md §5.4).
     */
    public function glyph(): string
    {
        return match ($this) {
            self::Pending, self::Published => '⏳',
            self::Running => '▶️',
            self::Closed => '✅',
        };
    }
}
