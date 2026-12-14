<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Comment un jeu se gagne (#276), réglé à l'ajout du jeu au catalogue.
 *
 * - **Manches gagnantes** : l'existant, la première équipe ou le premier
 *   joueur à `legs_to_win` manches.
 * - **Points** : chaque équipe marque un total, le plus haut gagne (#277).
 * - **Dernier survivant** : toutes les équipes ensemble, le desk désigne le
 *   joueur qui reste ; son équipe gagne (#278).
 *
 * Dans les contrats et non dans le domaine de Games : `CatalogueEntry` et
 * `CatalogueGame` l'exposent, et Teams le lira pour saisir un score (#277).
 * Un module n'importe d'un autre que ses contrats (doc/01-architecture.md
 * §3.4).
 */
enum ScoringMode: string
{
    case Legs = 'legs';
    case Points = 'points';
    case LastStanding = 'last_standing';

    /**
     * Le choix d'un formulaire : vide, le défaut (manches gagnantes) ;
     * inconnu, null. Le même décodage pour l'ajout et le réglage.
     */
    public static function fromChoice(string $choice): ?self
    {
        return '' === $choice ? self::Legs : self::tryFrom($choice);
    }

    /** Un match aux points : le total de chaque équipe, saisi en un geste (#277). */
    public function isOnPoints(): bool
    {
        return self::Points === $this;
    }

    /** Un tour sur ce jeu publie une bataille, toutes les équipes ensemble (#278). */
    public function isLastStanding(): bool
    {
        return self::LastStanding === $this;
    }

    /** Ce que comptent les deux nombres d'un score, pour l'écran (#277). */
    public function unit(): string
    {
        return self::Points === $this ? 'points' : 'manches';
    }

    /** Le mode ordinaire, que les lignes du desk ne répètent pas. */
    public function isDefault(): bool
    {
        return self::Legs === $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::Legs => 'Manches gagnantes',
            self::Points => 'Points',
            self::LastStanding => 'Dernier survivant',
        };
    }

    /**
     * Un duel 1v1 se joue en manches gagnantes ; les deux autres modes
     * opposent des équipes.
     */
    public function needsTeams(): bool
    {
        return self::Legs !== $this;
    }

    /**
     * Le dernier survivant réunit toutes les équipes dans une seule partie :
     * un marché à deux camps n'a rien à y désigner (#278).
     */
    public function allowsBets(): bool
    {
        return self::LastStanding !== $this;
    }
}
