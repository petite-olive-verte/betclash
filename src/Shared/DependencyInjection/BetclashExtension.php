<?php

declare(strict_types=1);

namespace App\Shared\DependencyInjection;

use App\Shared\Config\BetclashConfig;
use App\Shared\Config\BettingConfig;
use App\Shared\Config\DisplayConfig;
use App\Shared\Config\DuelsConfig;
use App\Shared\Config\EventConfig;
use App\Shared\Config\EventRules;
use App\Shared\Config\RewardsConfig;
use App\Shared\Config\TeamsConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * Traduit `config/betclash.yaml` en un graphe d'objets typés, construit une
 * fois pour toutes à la compilation du conteneur.
 */
final class BetclashExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{
         *     event: array{name: string, edition: string, slug: string, timezone: string, starts_at: string, ends_at: string|null},
         *     duels: array{legs_to_win: int, points: array<string, int>, fixed_match_penalty: int},
         *     teams: array{size: int, legs_to_win: int, points: array<string, int>},
         *     betting: array{starting_tokens: int, max_stake_ratio: float, house_seed: int, rewards: array{duel_won: int, team_match_won: int, game_approved: int, best_game: int}},
         *     titles: list<string>,
         *     display: array{light_from: string, light_until: string},
         * } $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->register(BetclashConfig::class, BetclashConfig::class)
            ->setPublic(true)
            ->setArguments([
                new Definition(EventConfig::class, [
                    $config['event']['name'],
                    $config['event']['edition'],
                    $config['event']['slug'],
                    $config['event']['timezone'],
                    $config['event']['starts_at'],
                    $config['event']['ends_at'],
                ]),
                new Definition(EventRules::class, [
                    new Definition(DuelsConfig::class, [
                        $config['duels']['legs_to_win'],
                        $config['duels']['points'],
                        $config['duels']['fixed_match_penalty'],
                    ]),
                    new Definition(TeamsConfig::class, [
                        $config['teams']['size'],
                        $config['teams']['legs_to_win'],
                        $config['teams']['points'],
                    ]),
                    new Definition(BettingConfig::class, [
                        $config['betting']['starting_tokens'],
                        $config['betting']['max_stake_ratio'],
                        $config['betting']['house_seed'],
                        new Definition(RewardsConfig::class, [
                            $config['betting']['rewards']['duel_won'],
                            $config['betting']['rewards']['team_match_won'],
                            $config['betting']['rewards']['game_approved'],
                            $config['betting']['rewards']['best_game'],
                        ]),
                    ]),
                    $config['titles'],
                ]),
                new Definition(DisplayConfig::class, [
                    $config['display']['light_from'],
                    $config['display']['light_until'],
                ]),
            ])
        ;
    }
}
