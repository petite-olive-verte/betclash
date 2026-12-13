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
 * §6 fixe pour cette vue et celui de l'artboard « Maître · Draft ». Le draft
 * n'a pas de phase à lui : il ouvre celle des matchs d'équipe (ADR-047).
 *
 * `match` est le match d'équipe du dimanche, la vue phare de l'après-midi
 * (MVP-22). doc/07-temps-reel.md §6 ne l'énumère pas ; le plan MVP la demande,
 * et le MVP gagne.
 *
 * `vote` est le scrutin du meilleur jeu, le dimanche soir : les jeux en lice
 * pendant qu'on vote, combien ont voté une fois le vote fermé. Le jeu élu,
 * lui, attend son titre à la remise des prix (#255).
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
    case Slogans = 'slogans';
    case TeamMatch = 'match';
    case Vote = 'vote';
    case SloganVote = 'slogan_vote';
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
            self::Slogans => 'Les slogans',
            self::TeamMatch => 'Le match d\'équipe',
            self::Vote => 'Le vote du meilleur jeu',
            self::SloganVote => 'Le vote du slogan',
            self::Ceremony => 'La cérémonie',
        };
    }

    /** Ce que le commissaire attend de la salle en la projetant. */
    /**
     * Les vues qu'une partie peut remplir (#298) : ni grille ni duel sans
     * duels, ni vote du meilleur jeu sans ce vote. Le desk ne propose que
     * celles-là, et refuse les autres.
     *
     * @return list<self>
     */
    public static function offered(bool $duels, bool $bestGameVote): array
    {
        return \array_values(\array_filter(self::cases(), static fn (self $view): bool => match ($view) {
            self::Round, self::Duel => $duels,
            self::Vote => $bestGameVote,
            default => true,
        }));
    }

    public function hint(): string
    {
        return match ($this) {
            self::Lobby => 'Le code, le QR et qui est déjà entré.',
            self::Round => 'Tous les duels du tour, avec leurs cotes.',
            self::Duel => 'Un duel en grand, son score et son marché.',
            self::Ranking => 'Les dix premiers de chaque classement, à tour de rôle.',
            self::Draft => 'Les équipes, et qui reste à placer.',
            self::Slogans => 'Les équipes, et celles qui ont déposé leur slogan, sans le texte.',
            self::TeamMatch => 'Le match du moment, son score et son marché.',
            self::Vote => 'Les jeux en lice, puis combien ont voté.',
            self::SloganVote => 'Les slogans en lice, puis combien ont voté, jamais qui mène.',
            self::Ceremony => 'Les titres, révélés un par un depuis l\'espace commissaire.',
        };
    }
}
