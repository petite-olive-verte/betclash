<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Config\BettingConfig;
use App\Shared\Config\DuelsConfig;
use App\Shared\Config\EventRules;
use App\Shared\Config\RewardsConfig;
use App\Shared\Config\TeamsConfig;

/**
 * Les règles de l'édition 2, telles que `config/betclash.yaml` les donne
 * (#171), pour les tests qui construisent un évènement à la main plutôt que
 * par les fixtures. `EventRulesTest` vérifie qu'elles collent au YAML.
 */
trait UsesTheEditionRules
{
    protected static function theEditionRules(): EventRules
    {
        $points = ['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0];

        return new EventRules(
            new DuelsConfig(3, $points, -3),
            new TeamsConfig(4, 3, $points),
            new BettingConfig(100, 0.20, 5, new RewardsConfig(10, 10, 10, 0)),
            ['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'],
        );
    }
}
