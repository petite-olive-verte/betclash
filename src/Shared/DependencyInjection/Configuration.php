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
    /**
     * Le message d'un barème qui ne colle pas à son format. Le `%s` que le
     * composant Config remplit est la section entière : c'est au déploiement
     * qu'on lit ce message, sans le fichier sous les yeux, et voir le barème
     * à côté de son `legs_to_win` évite un aller-retour.
     */
    private const string SCALE_MISMATCH = 'Le barème ne couvre pas exactement les scores de son « legs_to_win » : il lui faut une ligne par score possible, des deux côtés, et aucune autre. Lu : %s.';

    /**
     * Les deux bornes du jour et de la nuit (#139), sur le même principe : on
     * lit ces messages au déploiement, sans le fichier sous les yeux, donc ils
     * redisent ce qui a été écrit.
     */
    private const string BOUND_UNREADABLE = 'Une borne du jour s\'écrit « HH:MM », de 00:00 à 23:59. Lu : %s.';

    private const string BOUNDS_MISMATCH = 'La salle passe au clair puis au sombre dans la même journée : la borne du matin doit précéder celle du soir, et lui être différente. Lu : %s.';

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
                    ->validate()
                        ->ifTrue(self::scaleMissesItsFormat(...))
                        ->thenInvalid(self::SCALE_MISMATCH)
                    ->end()
                    ->children()
                        ->integerNode('legs_to_win')->min(1)->defaultValue(3)->end()
                        ->arrayNode('points')
                            // Sans quoi le composant Config transformerait la
                            // clé « 3-0 » du barème en « 3_0 ».
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('score')
                            ->integerPrototype()->end()
                            // Le défaut suit le `legs_to_win` par défaut, sans
                            // quoi une édition minimale se ferait refuser par
                            // la cohérence qu'on valide juste au-dessus.
                            ->defaultValue(['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0])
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
                    ->validate()
                        ->ifTrue(self::scaleMissesItsFormat(...))
                        ->thenInvalid(self::SCALE_MISMATCH)
                    ->end()
                    ->children()
                        // La taille d'une équipe, et non leur nombre : le
                        // nombre d'équipes se déduit de l'effectif du moment
                        // (#137). Ce que le fichier règle ici n'est que la
                        // valeur proposée au commissaire.
                        ->integerNode('size')->min(2)->defaultValue(4)->end()
                        ->integerNode('legs_to_win')->min(1)->defaultValue(3)->end()
                        // Le barème du dimanche. doc/03-flow-partie.md §8
                        // départage l'*Équipe championne* par des points que
                        // rien d'autre ne produirait. Il vaut celui des duels
                        // depuis #148, où le dimanche a pris le format du
                        // samedi, mais il reste le sien : chaque barème se
                        // valide contre le `legs_to_win` de sa propre section.
                        ->arrayNode('points')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('score')
                            ->integerPrototype()->end()
                            ->defaultValue(['3-0' => 4, '3-1' => 3, '3-2' => 3, '2-3' => 1, '1-3' => 1, '0-3' => 0])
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
                ->arrayNode('display')
                    ->addDefaultsIfNotSet()
                    ->validate()
                        ->ifTrue(static fn (array $display): bool => self::boundsDoNotMakeADay($display))
                        ->thenInvalid(self::BOUNDS_MISMATCH)
                    ->end()
                    ->children()
                        ->scalarNode('light_from')
                            ->defaultValue('08:00')
                            ->validate()
                                ->ifTrue(static fn (string $bound): bool => !self::isAnHourOfTheDay($bound))
                                ->thenInvalid(self::BOUND_UNREADABLE)
                            ->end()
                        ->end()
                        ->scalarNode('light_until')
                            ->defaultValue('19:00')
                            ->validate()
                                ->ifTrue(static fn (string $bound): bool => !self::isAnHourOfTheDay($bound))
                                ->thenInvalid(self::BOUND_UNREADABLE)
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }

    /**
     * Une plage qui croise minuit, ou deux bornes confondues, est presque
     * toujours une faute de frappe : une salle ne bascule pas au milieu de la
     * nuit, et `Daylight` compte la borne du matin comme atteinte et celle du
     * soir comme non atteinte — deux bornes égales ne laisseraient jamais le
     * jour se lever.
     *
     * @param array<mixed, mixed> $display
     */
    private static function boundsDoNotMakeADay(array $display): bool
    {
        $from = $display['light_from'] ?? null;
        $until = $display['light_until'] ?? null;

        // Inatteignable en pratique : une borne illisible a déjà été refusée,
        // sous un message qui parle d'elle. Même raison que pour le barème.
        if (!\is_string($from) || !\is_string($until)) {
            return false;
        }

        return $from >= $until;
    }

    private static function isAnHourOfTheDay(string $bound): bool
    {
        return 1 === \preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $bound);
    }

    private static function isNotADate(?string $value): bool
    {
        return null !== $value && false === \strtotime($value);
    }

    /**
     * Le barème couvre-t-il autre chose que les scores de son format ?
     *
     * Une clé manquante rendrait 0 point en silence — `pointsFor()` ne sait pas
     * distinguer « ce score ne rapporte rien » de « ce score n'est pas au
     * barème ». On préfère casser le cache du conteneur qu'une journée de
     * classement. Une clé en trop se refuse aussi : elle ne peut que venir d'un
     * format qu'on a cru changer.
     *
     * Chaque section se valide contre **son propre** `legs_to_win` : le samedi
     * et le dimanche gardent des formats différents sans se gêner.
     *
     * @param array<mixed, mixed> $section
     */
    private static function scaleMissesItsFormat(array $section): bool
    {
        $legsToWin = $section['legs_to_win'] ?? null;
        $points = $section['points'] ?? null;

        // Inatteignable en pratique : `integerNode` et `arrayNode` ont déjà
        // refusé tout ce qui n'a pas ces types quand cette validation-ci
        // s'exécute. On ne juge pas la cohérence de ce qu'on n'a pas su lire —
        // ce serait juger deux fois la même faute, et sous un message qui ne
        // parlerait pas de la bonne.
        if (!\is_int($legsToWin) || !\is_array($points)) {
            return false;
        }

        $expected = self::scoresFor($legsToWin);
        $written = \array_keys($points);

        \sort($expected);
        \sort($written);

        return $expected !== $written;
    }

    /**
     * Les scores qu'un duel en $legsToWin manches gagnantes peut rendre, des
     * deux côtés : le vainqueur en prend $legsToWin, le perdant de 0 à
     * $legsToWin − 1.
     *
     * @return list<string>
     */
    private static function scoresFor(int $legsToWin): array
    {
        $scores = [];

        for ($loser = 0; $loser < $legsToWin; ++$loser) {
            $scores[] = \sprintf('%d-%d', $legsToWin, $loser);
            $scores[] = \sprintf('%d-%d', $loser, $legsToWin);
        }

        return $scores;
    }
}
