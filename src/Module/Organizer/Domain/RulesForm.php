<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Shared\Config\EventRules;

/**
 * Ce que les étapes 2 et 3 de l'assistant font des règles d'une partie
 * (#172) : le format des rencontres, puis les barèmes, les jetons, le
 * plafond, et les titres de la cérémonie dans leur ordre (#281). Les formulaires arrivent bruts ; `EventRules` juge ensuite le
 * tout, barème compris.
 */
final class RulesForm
{
    /** Les bornes de ce qu'on règle à la main : au-delà, une partie ne se joue plus en un week-end. */
    public const int MAX_LEGS_TO_WIN = 5;

    /**
     * L'étape 2 : les manches gagnantes des duels et des matchs. Elles valent
     * pour toute la partie (ADR-041). La taille des équipes se choisit au
     * desk, quand on sait combien de joueurs sont là.
     *
     * @param array<array-key, mixed> $form
     */
    public static function format(EventRules $rules, array $form): EventRules
    {
        $rules = $rules->withDuelLegsToWin(self::bounded($form, 'duel_legs_to_win', 1, self::MAX_LEGS_TO_WIN, $rules->duels->legsToWin));

        return $rules->withTeamFormat(
            self::bounded($form, 'team_legs_to_win', 1, self::MAX_LEGS_TO_WIN, $rules->teams->legsToWin),
            $rules->teams->size,
        );
    }

    /**
     * L'étape 3 : chaque ligne des barèmes, la pénalité du match arrangé, les
     * jetons et le plafond, saisi en pour cent.
     *
     * @param array<array-key, mixed> $form
     *
     * @throws InvalidSetup si une valeur n'est pas un nombre entier, ou si une ligne de barème est vidée
     */
    public static function scoring(EventRules $rules, array $form): EventRules
    {
        $data = $rules->toArray();

        foreach (['duels' => 'duel_points', 'teams' => 'team_points'] as $section => $field) {
            $lines = \is_array($form[$field] ?? null) ? $form[$field] : [];

            foreach ($data[$section]['points'] as $score => $stored) {
                $data[$section]['points'][$score] = self::scaleLine($lines, $score, $stored);
            }
        }

        // Aux Jeux de Noël Lyve (#298), une victoire d'équipe vaut un seul
        // nombre et une défaite rien : chaque score gagnant du barème prend
        // ce nombre, chaque score perdant 0, et `TeamsConfig::pointsForAWin()`
        // le rend.
        if (\array_key_exists('team_win_points', $form)) {
            $win = self::integer($form, 'team_win_points', EventRules::fromArray($data)->teams->pointsForAWin());

            foreach (\array_keys($data['teams']['points']) as $score) {
                [$for, $against] = \array_map('intval', \explode('-', $score));

                $data['teams']['points'][$score] = $for > $against ? $win : 0;
            }
        }

        $data['duels']['fixed_match_penalty'] = self::integer($form, 'fixed_match_penalty', $data['duels']['fixed_match_penalty']);
        $data['betting']['starting_tokens'] = self::integer($form, 'starting_tokens', $data['betting']['starting_tokens']);
        $data['betting']['max_stake_ratio'] = self::integer($form, 'max_stake_percent', (int) \round($data['betting']['max_stake_ratio'] * 100)) / 100;

        foreach ($data['betting']['rewards'] as $reward => $stored) {
            $data['betting']['rewards'][$reward] = self::integer($form, $reward, $stored);
        }

        return EventRules::fromArray($data);
    }

    /**
     * Les titres de la cérémonie, à l'étape 3 (#281) : une case par titre et
     * son rang de révélation. Les titres cochés, dans l'ordre des rangs.
     *
     * @param array<array-key, mixed> $form    `titles[<clé>][on]`, `titles[<clé>][order]`
     * @param array<string, string>   $options le libellé de chaque titre connu, par clé
     *
     * @throws InvalidSetup aucun titre, un rang vide, non entier ou en double
     */
    public static function titles(EventRules $rules, array $form, array $options): EventRules
    {
        if (!\is_array($form['titles'] ?? null)) {
            return $rules;
        }

        $chosen = [];

        foreach ($form['titles'] as $key => $line) {
            if (!\is_string($key) || !\array_key_exists($key, $options) || !\is_array($line) || !isset($line['on'])) {
                continue;
            }

            $order = \is_string($line['order'] ?? null) ? \trim($line['order']) : '';

            if (1 !== \preg_match('/^\d+$/', $order)) {
                throw new InvalidSetup(\sprintf('Donne un rang de révélation à « %s ».', $options[$key]));
            }

            if (\in_array((int) $order, $chosen, true)) {
                throw new InvalidSetup(\sprintf('Deux titres ont le rang %d : chacun le sien.', (int) $order));
            }

            $chosen[$key] = (int) $order;
        }

        if ([] === $chosen) {
            throw new InvalidSetup('Choisis au moins un titre à remettre.');
        }

        \asort($chosen);

        return $rules->withTitles(\array_keys($chosen));
    }

    /**
     * Les lignes du panneau des titres : ceux de la partie d'abord, dans leur
     * ordre, puis les autres, sans rang.
     *
     * Après un refus, ce que l'organisateur avait coché et tapé revient tel
     * quel : il corrige un rang, il ne refait pas son choix.
     *
     * @param array<string, string>   $options
     * @param array<array-key, mixed> $submitted le formulaire refusé, s'il y en a un
     *
     * @return list<array{key: string, label: string, order: int|string|null}>
     */
    public static function titleChoices(EventRules $rules, array $options, array $submitted = []): array
    {
        if (\is_array($submitted['titles'] ?? null)) {
            $rows = [];

            foreach ($options as $key => $label) {
                $line = $submitted['titles'][$key] ?? null;
                $order = \is_array($line) && \is_string($line['order'] ?? null) ? $line['order'] : '';
                $rows[] = ['key' => $key, 'label' => $label, 'order' => \is_array($line) && isset($line['on']) ? $order : null];
            }

            return $rows;
        }

        $rows = [];

        foreach ($rules->titles as $index => $key) {
            if (\array_key_exists($key, $options)) {
                $rows[] = ['key' => $key, 'label' => $options[$key], 'order' => $index + 1];
            }
        }

        foreach ($options as $key => $label) {
            if (!\in_array($key, $rules->titles, true)) {
                $rows[] = ['key' => $key, 'label' => $label, 'order' => null];
            }
        }

        return $rows;
    }

    /**
     * Une ligne de barème. Absente du formulaire (le barème des matchs quand
     * il n'y a pas de matchs), elle garde sa valeur ; **vidée**, elle se
     * refuse : un barème incomplet ne s'enregistre pas.
     *
     * @param array<array-key, mixed> $lines
     */
    private static function scaleLine(array $lines, string $score, int $stored): int
    {
        if (!\array_key_exists($score, $lines)) {
            return $stored;
        }

        if ('' === \trim(\is_scalar($lines[$score]) ? (string) $lines[$score] : '')) {
            throw new InvalidSetup(\sprintf('Le barème doit avoir une valeur pour chaque score : il en manque une pour %s.', \str_replace('-', ' – ', $score)));
        }

        return self::integer($lines, $score, $stored);
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function integer(array $form, string $key, int $default): int
    {
        $value = $form[$key] ?? null;

        if (null === $value || '' === $value) {
            return $default;
        }

        if (!\is_string($value) || 1 !== \preg_match('/^-?\d+$/', \trim($value))) {
            throw new InvalidSetup('Chaque valeur est un nombre entier.');
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function bounded(array $form, string $key, int $min, int $max, int $default): int
    {
        return \max($min, \min($max, self::integer($form, $key, $default)));
    }
}
