<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * Ce qu'une mise devient (doc/02-base-de-donnees.md §6). Rien ne s'efface :
 * une mise retirée reste en base avec son heure, comme une ligne du livre de
 * comptes.
 */
enum BetStatus: string
{
    case Active = 'active';
    case Withdrawn = 'withdrawn';
    case Won = 'won';
    case Lost = 'lost';
    case Refunded = 'refunded';

    /**
     * Ce qu'en dit la ligne « mes mises » de la page marché (MVP-11). Une mise
     * en jeu ne s'annonce pas : c'est l'état normal, et l'écran le montre déjà
     * par son bouton « retirer ».
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => '',
            self::Withdrawn => 'retirée',
            self::Won => 'gagnée',
            self::Lost => 'perdue',
            self::Refunded => 'remboursée',
        };
    }

    /**
     * Seule la mise encore posée pèse dans la cagnotte du camp, donc dans la
     * cote : un retrait rend les jetons et sort du calcul.
     */
    public function countsInPool(): bool
    {
        return self::Active === $this;
    }
}
