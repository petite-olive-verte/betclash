<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Shared\Config\EventRules;

/**
 * Ce que les étapes 2 et 3 de l'assistant font des règles d'une partie
 * (#172) : le format des rencontres, puis les barèmes, les jetons et le
 * plafond. Les formulaires arrivent bruts ; `EventRules` juge ensuite le
 * tout, barème compris.
 */
final class RulesForm
{
    /** Les bornes de ce qu'on règle à la main : au-delà, une partie ne se joue plus en un week-end. */
    public const int MAX_LEGS_TO_WIN = 5;

    public const int MAX_TEAM_SIZE = 8;

    /**
     * L'étape 2 : les manches gagnantes des duels et des matchs, la taille
     * des équipes. Elles valent pour toute la partie (ADR-041).
     *
     * @param array<array-key, mixed> $form
     */
    public static function format(EventRules $rules, array $form): EventRules
    {
        $rules = $rules->withDuelLegsToWin(self::bounded($form, 'duel_legs_to_win', 1, self::MAX_LEGS_TO_WIN, $rules->duels->legsToWin));

        return $rules->withTeamFormat(
            self::bounded($form, 'team_legs_to_win', 1, self::MAX_LEGS_TO_WIN, $rules->teams->legsToWin),
            self::bounded($form, 'team_size', 2, self::MAX_TEAM_SIZE, $rules->teams->size),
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

        $data['duels']['fixed_match_penalty'] = self::integer($form, 'fixed_match_penalty', $data['duels']['fixed_match_penalty']);
        $data['betting']['starting_tokens'] = self::integer($form, 'starting_tokens', $data['betting']['starting_tokens']);
        $data['betting']['max_stake_ratio'] = self::integer($form, 'max_stake_percent', (int) \round($data['betting']['max_stake_ratio'] * 100)) / 100;

        foreach ($data['betting']['rewards'] as $reward => $stored) {
            $data['betting']['rewards'][$reward] = self::integer($form, $reward, $stored);
        }

        return EventRules::fromArray($data);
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
