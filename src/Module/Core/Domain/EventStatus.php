<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Cycle de vie d'un évènement (doc/03-flow-partie.md §1).
 */
enum EventStatus: string
{
    case Draft = 'draft';
    case Open = 'open';
    case Running = 'running';
    case Finished = 'finished';
    case Archived = 'archived';

    /** Ce que le commissaire lit d'une partie, jamais la valeur de l'enum. */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'en préparation',
            self::Open => 'ouverte',
            self::Running => 'lancée',
            self::Finished => 'terminée',
            self::Archived => 'archivée',
        };
    }
}
