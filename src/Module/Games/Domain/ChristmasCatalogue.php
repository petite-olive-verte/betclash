<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

use App\Module\Games\Contract\ScoringMode;

/**
 * Les jeux des Jeux de Noël Lyve (#298, épique #275), tels que l'organisateur
 * les a décrits : trois jeux d'équipe, deux aux points avec paris, un au
 * dernier survivant, sans.
 *
 * Des données, rien d'autre, comme `StarterCatalogue` : l'assistant les
 * reprend dans une partie de Noël, et la partie de test les monte.
 */
final class ChristmasCatalogue
{
    /**
     * @var list<array{name: string, material: string, rules: string, win: string, minutes: int, scoring: ScoringMode, bets: bool}>
     */
    private const array ENTRIES = [
        [
            'name' => 'Pong-œuf',
            'material' => 'Des balles, un verre et des boîtes à œufs de 2, 4 et 6',
            'rules' => 'Chaque joueur lance deux balles. Verre 5 points, boîte de 2 : 4 points, boîte de 4 : 2 points, boîte de 6 : 1 point ; une balle directe, sans rebond, compte double.',
            'win' => 'L\'équipe qui marque le plus de points',
            'minutes' => 25,
            'scoring' => ScoringMode::Points,
            'bets' => true,
        ],
        [
            'name' => 'Car-ton palet',
            'material' => 'Des palets et des cartons troués, sur une table haute',
            'rules' => 'Façon curling : chaque joueur fait glisser ses palets dans les trous des cartons, chaque trou vaut ses points.',
            'win' => 'L\'équipe qui marque le plus de points',
            'minutes' => 25,
            'scoring' => ScoringMode::Points,
            'bets' => true,
        ],
        [
            'name' => 'Bataille des ballons',
            'material' => 'Un ballon accroché à la cheville de chacun',
            'rules' => 'Toutes les équipes ensemble, mélangées : chacun crève les ballons des autres en gardant le sien.',
            'win' => 'Le dernier ballon intact fait gagner son équipe',
            'minutes' => 10,
            'scoring' => ScoringMode::LastStanding,
            'bets' => false,
        ],
    ];

    /**
     * @return list<array{name: string, material: string, rules: string, win: string, minutes: int, scoring: ScoringMode, bets: bool}>
     */
    public static function games(): array
    {
        return self::ENTRIES;
    }
}
