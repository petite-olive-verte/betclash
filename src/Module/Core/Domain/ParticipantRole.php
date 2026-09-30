<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * « Je joue » ou « je regarde » : un spectateur parie et vote, mais n'entre
 * pas dans l'appariement.
 */
enum ParticipantRole: string
{
    case Player = 'player';
    case Spectator = 'spectator';

    /** Ce que le téléphone écrit sous le pseudo, et la salle dans sa liste. */
    public function label(): string
    {
        return match ($this) {
            self::Player => 'Joueur',
            self::Spectator => 'Public',
        };
    }
}
