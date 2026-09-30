<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Un jeu se joue en 1v1 ou en équipe, jamais les deux (#149).
 *
 * Le format « Les deux » a disparu : le même jeu apparaissait des deux côtés
 * du desk, et le commissaire ne voyait plus ce qui restait pour le dimanche.
 * Un jeu qui se joue les deux jours est deux jeux (ADR-031).
 *
 * Chaque format nomme aussi sa partie du desk, « Duel 1v1 » ou « Duel
 * équipes », avec son glyphe : Les jeux, Les tours, Les duels et Les matchs
 * les écrivent tous par ici.
 */
enum GameFormat: string
{
    case Duel = 'duel';
    case Team = 'team';

    /**
     * Ce qu'on en lit à l'écran. Le libellé vit ici plutôt que dans les
     * gabarits, où chaque page en tiendrait sa copie.
     */
    public function label(): string
    {
        return match ($this) {
            self::Duel => 'Duel 1v1',
            self::Team => 'Duel équipes',
        };
    }

    /**
     * La clé de l'icône de la partie, toujours suivie de son libellé : la
     * cible pour le 1v1, le groupe pour les équipes — les clés de la page
     * publique (#165).
     */
    public function icon(): string
    {
        return match ($this) {
            self::Duel => 'duel',
            self::Team => 'team',
        };
    }
}
