<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le rôle d'un membre de l'équipe d'organisation (#174, doc/02 §3). Les deux
 * donnent le desk entier dans cette passe : le MVP n'a qu'un droit, `staff`
 * (ADR-042). Le rôle se note pour que la salle sache qui fait quoi.
 */
enum StaffRole: string
{
    case Commissioner = 'commissioner';
    case Scorekeeper = 'scorekeeper';

    public function label(): string
    {
        return match ($this) {
            self::Commissioner => 'Commissaire',
            self::Scorekeeper => 'Greffier',
        };
    }

    public function duty(): string
    {
        return match ($this) {
            self::Commissioner => 'Pilote les phases, génère les tours, annule, pénalise.',
            self::Scorekeeper => 'Saisit les manches depuis son téléphone.',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Commissioner => 'dispute',
            self::Scorekeeper => 'write',
        };
    }
}
