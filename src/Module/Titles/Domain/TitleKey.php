<?php

declare(strict_types=1);

namespace App\Module\Titles\Domain;

/**
 * Les distinctions de la remise des prix (MVP-24, doc/12-glossaire.md
 * « Titre ») : les cinq du week-end, et les deux de l'Olympiade de Noël
 * (#281), le meilleur slogan et le gagnant des gagnants.
 *
 * `config/betclash.yaml` ne donne que les clés, et leur ordre est celui de la
 * révélation. La règle de chacune est **câblée ici**, pas lue depuis une
 * colonne : doc/02-base-de-donnees.md prévoit une `rule` en jsonb pour la v1,
 * mais des règles écrites en dur dans un enum se relisent mieux qu'un jsonb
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
    case BestSlogan = 'best_slogan';
    case WinnerOfWinners = 'winner_of_winners';

    /**
     * Les titres qu'une partie ne décerne que si elle a de quoi : un vote du
     * slogan dépouillé, une bataille réglée (#281). Sans, ils ne s'enregistrent
     * pas, et la cérémonie compte un titre de moins plutôt qu'un « Non
     * décerné » qui n'aurait aucun sens dans cette partie.
     */
    public function needsItsGame(): bool
    {
        return self::BestSlogan === $this || self::WinnerOfWinners === $this;
    }

    /** Ce que la salle lit sur le mur au moment de la révélation. */
    public function label(): string
    {
        return match ($this) {
            self::DuelChampion => 'Champion des duels',
            self::TeamChampion => 'Équipe championne',
            self::BestBettor => 'Meilleur parieur',
            self::BestCreator => 'Meilleur créateur',
            self::AbsoluteChampion => 'Champion absolu',
            self::BestSlogan => 'Meilleur slogan',
            self::WinnerOfWinners => 'Gagnant des gagnants',
        };
    }
}
