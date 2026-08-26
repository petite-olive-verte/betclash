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
}
