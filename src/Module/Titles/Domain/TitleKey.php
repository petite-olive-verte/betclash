<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Les cinq distinctions de la remise des prix (MVP-24,
 * doc/12-glossaire.md « Titre »).
 *
 * `config/betclash.yaml` ne donne que les clés, et leur ordre est celui de la
 * révélation. La règle de chacune est **câblée ici**, pas lue depuis une
 * colonne : doc/02-base-de-donnees.md prévoit une `rule` en jsonb pour la v1,
 * mais cinq règles écrites en dur dans un enum se relisent mieux qu'un jsonb
 * qu'aucune interface n'édite, et le plan MVP l'emporte
 * (doc/13-tickets.md §1).
 */
enum TitleKey: string
{
    case DuelChampion = 'duel_champion';
    case TeamChampion = 'team_champion';
    case BestBettor = 'best_bettor';
    case BestCreator = 'best_creator';
    case AbsoluteChampion = 'absolute_champion';

    /** Ce que la salle lit sur le mur au moment de la révélation. */
    public function label(): string
    {
        return match ($this) {
            self::DuelChampion => 'Champion des duels',
            self::TeamChampion => 'Équipe championne',
            self::BestBettor => 'Meilleur parieur',
            self::BestCreator => 'Meilleur créateur',
            self::AbsoluteChampion => 'Champion absolu',
        };
    }
}
