<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Un jeu proposé n'entre au catalogue qu'une fois validé par le commissaire.
 */
enum GameStatus: string
{
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Retired = 'retired';
}
