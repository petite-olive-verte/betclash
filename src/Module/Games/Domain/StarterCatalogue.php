<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Le catalogue de départ : les huit jeux de l'Olympiade de l'adresse
 * (doc/14-design-brief.md §8), et leurs jumeaux d'équipe.
 *
 * Des données, rien d'autre. Les fixtures en montent l'édition, et
 * l'assistant de l'organisateur les reprend dans un brouillon (#173) : les
 * deux lisent ici, et le module Games ne dépend pas du jeu de démo.
 */
final class StarterCatalogue
{
    /**
     * Les jeux, tels qu'ils sont listés dans doc/14-design-brief.md §8.
     *
     * Tous ces jeux se jouent en 1v1. Ceux qui se jouent aussi en équipe ont
     * un jumeau, « <nom> en équipe », posé à côté : un jeu n'a qu'un format
     * depuis #149, donc le même jeu les deux jours fait deux jeux.
     *
     * @var list<array{name: string, material: string, rules: string, win: string, format: GameFormat, alsoInTeam: bool, minutes: int}>
     */
    private const array ENTRIES = [
        [
            'name' => 'Fléchettes molles',
            'material' => 'Une cible aimantée, six fléchettes molles, une ligne de tir à 2,37 m.',
            'rules' => "Trois fléchettes par joueur, à tour de rôle.\nOn additionne les points de la volée.\nUne fléchette tombée ne compte pas.",
            'win' => 'Le plus grand total sur trois volées.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 6,
        ],
        [
            'name' => 'Palet breton',
            'material' => 'Une planche, six palets en laiton, un maître.',
            'rules' => "On lance le maître, puis chacun ses palets.\nLe palet le plus proche du maître marque.\nUn palet hors planche est perdu.",
            'win' => 'Le premier à 12 points.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 8,
        ],
        [
            'name' => 'Mölkky',
            'material' => 'Douze quilles numérotées, un lanceur, une zone de 3 m.',
            'rules' => "Une seule quille tombée : on marque son numéro.\nPlusieurs quilles : on marque leur nombre.\nOn relève les quilles là où elles tombent.",
            'win' => 'Exactement 50 points ; au-delà, on retombe à 25.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 10,
        ],
        [
            'name' => "Tir à l'élastique",
            'material' => 'Un élastique par joueur, dix gobelets empilés, une ligne à 3 m.',
            'rules' => "Dix tirs par joueur, un gobelet tombé vaut un point.\nOn ne franchit pas la ligne.\nLes gobelets tombés ne sont pas remis.",
            'win' => 'Le plus de gobelets tombés en dix tirs.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => false,
            'minutes' => 5,
        ],
        [
            'name' => 'Curling de table',
            'material' => 'Une table de 2 m, huit palets glissants, une cible tracée.',
            'rules' => "Chacun lance ses quatre palets en alternance.\nSeuls les palets dans la cible comptent.\nUn palet sorti de table est retiré.",
            'win' => 'Le meilleur total après deux tours de lancers.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 6,
        ],
        [
            'name' => "Lancer d'anneaux",
            'material' => 'Un support à piquets, six anneaux de corde, une ligne à 2,5 m.',
            'rules' => "Six anneaux par joueur.\nChaque piquet vaut la valeur inscrite à son pied.\nUn anneau qui ressort ne compte pas.",
            'win' => 'Le plus grand total sur six lancers.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 5,
        ],
        [
            'name' => 'Chamboule-tout',
            'material' => 'Douze boîtes en pyramide, trois balles lestées, une ligne à 4 m.',
            'rules' => "Trois balles par joueur.\nOn compte les boîtes sorties de la pyramide.\nLa pyramide est remontée entre les joueurs.",
            'win' => 'Le plus de boîtes tombées en trois balles.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 5,
        ],
        [
            'name' => 'Puissance 4 géant',
            'material' => 'Une grille géante, vingt-et-un jetons de chaque couleur.',
            'rules' => "On pose un jeton à tour de rôle.\nLe premier joueur est tiré au sort.\nGrille pleine sans alignement : on rejoue.",
            'win' => 'Quatre jetons alignés.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => false,
            'minutes' => 7,
        ],
    ];

    /**
     * Les jeux à créer, jumeaux d'équipe compris, dans l'ordre.
     *
     * @return list<array{name: string, material: string, rules: string, win: string, format: GameFormat, minutes: int}>
     */
    public static function games(): array
    {
        $games = [];

        foreach (self::ENTRIES as $entry) {
            $games[] = ['name' => $entry['name'], 'material' => $entry['material'], 'rules' => $entry['rules'], 'win' => $entry['win'], 'format' => $entry['format'], 'minutes' => $entry['minutes']];

            if ($entry['alsoInTeam']) {
                $games[] = ['name' => self::teamTwinName($entry['name']), 'material' => $entry['material'], 'rules' => $entry['rules'], 'win' => $entry['win'], 'format' => GameFormat::Team, 'minutes' => $entry['minutes']];
            }
        }

        return $games;
    }

    /**
     * Le nom du jumeau d'équipe d'un jeu 1v1. La migration de #149 écrit le
     * même, pour que les parties d'avant et les nouvelles se lisent pareil.
     */
    public static function teamTwinName(string $name): string
    {
        return $name.' en équipe';
    }
}
