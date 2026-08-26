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
     * Seule la mise encore posée pèse dans la cagnotte du camp, donc dans la
     * cote : un retrait rend les jetons et sort du calcul.
     */
    public function compteDansLaCagnotte(): bool
    {
        return self::Active === $this;
    }
}
