<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce que le vidéoprojecteur montre à la salle (MVP-18,
 * doc/07-temps-reel.md §6, doc/14-design-brief.md §2).
 *
 * Le mur n'a aucune interaction : il ne choisit pas sa vue, il l'obéit. Deux
 * mains la posent — le commissaire, depuis l'onglet « Écran » de son desk, et
 * la partie elle-même, quand un moment du programme s'ouvre (MVP-18b,
 * ADR-020) ; le choix du commissaire tient jusqu'au moment suivant. Elle est
 * portée par la partie — pas par le téléphone qui l'a choisie, sans quoi un
 * vidéoprojecteur qui redémarre repartirait sur le lobby au milieu du tour 3.
 *
 * `draft` porte les équipes du dimanche. C'est le nom que doc/07-temps-reel.md
 * §6 fixe pour cette vue, celui de l'artboard « Maître · Draft » et celui de
 * la phase (`PhaseKind::Draft`) — même si le draft en direct est coupé, le
 * moment du programme garde son nom (MVP-20).
 *
 * `match` est le match d'équipe du dimanche, la vue phare de l'après-midi
 * (MVP-22). doc/07-temps-reel.md §6 ne l'énumère pas ; le plan MVP la demande,
 * et le MVP gagne.
 *
 * `vote` est le scrutin du meilleur jeu, le dimanche soir : les jeux en lice
 * pendant qu'on vote, le jeu élu une fois le vote fermé — il reste au mur
 * jusqu'à ce que la remise des prix le remplace.
 *
 * `ceremony` ferme la marche (MVP-24) : c'est la dernière chose que le
 * vidéoprojecteur montre, et doc/07-temps-reel.md §6 l'énumère bien parmi les
 * vues portées par le canal `state`.
 */
enum MasterView: string
{
    case Lobby = 'lobby';
    case Round = 'round';
    case Duel = 'duel';
    case Ranking = 'ranking';
    case Draft = 'draft';
    case TeamMatch = 'match';
    case Vote = 'vote';
    case Ceremony = 'ceremony';

    /** Ce que le desk lit sur son bouton. */
    public function label(): string
    {
        return match ($this) {
            self::Lobby => 'Le lobby',
            self::Round => 'La grille du tour',
            self::Duel => 'Le duel en cours',
            self::Ranking => 'Le classement',
            self::Draft => 'Les équipes',
            self::TeamMatch => 'Le match d\'équipe',
            self::Vote => 'Le vote du meilleur jeu',
            self::Ceremony => 'La cérémonie',
        };
    }

    /** Ce que le commissaire attend de la salle en la projetant. */
    public function hint(): string
    {
        return match ($this) {
            self::Lobby => 'Le code, le QR et qui est déjà entré.',
            self::Round => 'Tous les duels du tour, avec leurs cotes.',
            self::Duel => 'Un duel en grand, son score et son marché.',
            self::Ranking => 'Les dix premiers au classement individuel.',
            self::Draft => 'Les équipes du dimanche, et qui reste à placer.',
            self::TeamMatch => 'Le match du moment, son score et son marché.',
            self::Vote => 'Les jeux en lice, puis le jeu élu.',
            self::Ceremony => 'Les titres, révélés un par un depuis le desk.',
        };
    }
}
