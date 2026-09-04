<?php

declare(strict_types=1);

namespace App\Shared\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * La forme attendue de `config/betclash.yaml`, validée à la compilation du
 * conteneur : une faute de frappe dans le barème casse le cache, pas la partie.
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('betclash');
        $root = $treeBuilder->getRootNode();

        $root
            ->children()
                ->arrayNode('event')
                    ->isRequired()
                    ->children()
                        ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('edition')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('slug')
                            ->isRequired()
                            ->validate()
                                ->ifTrue(static fn (string $slug): bool => 1 !== \preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug))
                                ->thenInvalid('Le slug %s doit être en minuscules, chiffres et tirets.')
                            ->end()
                        ->end()
                        ->scalarNode('timezone')
                            ->defaultValue('Europe/Paris')
                            ->validate()
                                ->ifTrue(static fn (string $timezone): bool => !\in_array($timezone, \DateTimeZone::listIdentifiers(), true))
                                ->thenInvalid('Le fuseau %s est inconnu.')
                            ->end()
                        ->end()
                        ->scalarNode('starts_at')
                            ->isRequired()
                            ->validate()
                                ->ifTrue(self::isNotADate(...))
                                ->thenInvalid('La date %s ne se lit pas.')
                            ->end()
                        ->end()
                        ->scalarNode('ends_at')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(self::isNotADate(...))
                                ->thenInvalid('La date %s ne se lit pas.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('duels')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('rounds')->min(1)->defaultValue(5)->end()
                        ->integerNode('legs_to_win')->min(1)->defaultValue(2)->end()
                        ->arrayNode('points')
                            // Sans quoi le composant Config transformerait la
                            // clé « 2-0 » du barème en « 2_0 ».
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('score')
                            ->integerPrototype()->end()
                            ->defaultValue(['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0])
                            ->validate()
                                ->ifTrue(static fn (array $points): bool => [] === $points)
                                ->thenInvalid('Le barème ne peut pas être vide.')
                            ->end()
                        ->end()
                        ->integerNode('fixed_match_penalty')->max(0)->defaultValue(-3)->end()
                    ->end()
                ->end()
                ->arrayNode('teams')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('count')->min(2)->defaultValue(4)->end()
                        ->integerNode('legs_to_win')->min(1)->defaultValue(2)->end()
                        // Le barème du dimanche. doc/13-tickets.md §2 ne le
                        // montre pas, et doc/03-flow-partie.md §8 départage
                        // pourtant l'*Équipe championne* par des points que
                        // rien d'autre ne produirait. Il vaut par défaut celui
                        // des duels, que `teams.legs_to_win` partage.
                        ->arrayNode('points')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('score')
                            ->integerPrototype()->end()
                            ->defaultValue(['2-0' => 4, '2-1' => 3, '1-2' => 1, '0-2' => 0])
                            ->validate()
                                ->ifTrue(static fn (array $points): bool => [] === $points)
                                ->thenInvalid('Le barème ne peut pas être vide.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('betting')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('starting_tokens')->min(1)->defaultValue(100)->end()
                        ->floatNode('max_stake_ratio')
                            ->defaultValue(0.20)
                            ->validate()
                                ->ifTrue(static fn (float $ratio): bool => $ratio <= 0.0 || $ratio > 1.0)
                                ->thenInvalid('Le plafond %s doit tenir dans ]0, 1].')
                            ->end()
                        ->end()
                        ->integerNode('house_seed')->min(0)->defaultValue(5)->end()
                        ->arrayNode('rewards')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('duel_won')->min(0)->defaultValue(10)->end()
                                ->integerNode('team_match_won')->min(0)->defaultValue(10)->end()
                                ->integerNode('game_approved')->min(0)->defaultValue(10)->end()
                                ->integerNode('best_game')->min(0)->defaultValue(50)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('titles')
                    ->scalarPrototype()->end()
                    ->defaultValue(['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'])
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }

    private static function isNotADate(?string $value): bool
    {
        return null !== $value && false === \strtotime($value);
    }
}
