<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * Les règles d'une partie (#171) : le format et le barème des duels et des
 * matchs, la taille des équipes, les jetons, le plafond de mise, les titres.
 *
 * Elles vivaient dans `config/betclash.yaml`, pour toutes les parties à la
 * fois. Elles sont désormais **portées par l'évènement**, en JSON dans
 * `core_event.rules`, et `betclash.yaml` n'en donne plus que la valeur par
 * défaut (`BetclashConfig::$defaultRules`). Deux parties d'une même instance
 * peuvent ainsi jouer deux barèmes.
 *
 * Le JSON reprend les clés du YAML, en `snake_case` : c'est la forme que
 * l'organisateur a déjà lue dans `betclash.yaml`.
 */
final readonly class EventRules
{
    /**
     * @param list<string> $titles clés des titres décernés, dans l'ordre de révélation
     *
     * @throws InvalidRules si un barème ne couvre pas son format, ou si un montant est impossible
     */
    public function __construct(
        public DuelsConfig $duels,
        public TeamsConfig $teams,
        public BettingConfig $betting,
        public array $titles,
    ) {
        self::refuseAScaleThatMissesItsFormat('duels', $duels->legsToWin, $duels->points);
        self::refuseAScaleThatMissesItsFormat('matchs d\'équipe', $teams->legsToWin, $teams->points);

        if ($duels->fixedMatchPenalty > 0) {
            throw new InvalidRules('La pénalité d\'un match arrangé retire des points, elle n\'en donne pas.');
        }

        if ($teams->size < 2) {
            throw new InvalidRules('Une équipe compte au moins deux joueurs.');
        }

        if ($betting->startingTokens < 1) {
            throw new InvalidRules('La cagnotte de départ compte au moins un jeton.');
        }

        if ($betting->maxStakeRatio <= 0.0 || $betting->maxStakeRatio > 1.0) {
            throw new InvalidRules('Le plafond de mise est une part de la cagnotte, entre 1 et 100 %.');
        }

        $rewards = $betting->rewards;

        if (\min($rewards->duelWon, $rewards->teamMatchWon, $rewards->gameApproved, $rewards->bestGame, $betting->houseSeed) < 0) {
            throw new InvalidRules('Une récompense en jetons ne peut pas être négative.');
        }
    }

    /**
     * Les duels passent à tant de manches gagnantes (#172). Si le nombre
     * change, le barème repart de celui par défaut pour ce format : l'ancien
     * n'en couvrirait plus les scores.
     */
    public function withDuelLegsToWin(int $legsToWin): self
    {
        if ($legsToWin === $this->duels->legsToWin) {
            return $this;
        }

        return new self(
            new DuelsConfig($legsToWin, Scale::byDefault($legsToWin), $this->duels->fixedMatchPenalty),
            $this->teams,
            $this->betting,
            $this->titles,
        );
    }

    /** Le format des matchs d'équipe, sur le même principe, et la taille des équipes. */
    public function withTeamFormat(int $legsToWin, int $size): self
    {
        $points = $legsToWin === $this->teams->legsToWin ? $this->teams->points : Scale::byDefault($legsToWin);

        return new self($this->duels, new TeamsConfig($size, $legsToWin, $points), $this->betting, $this->titles);
    }

    /**
     * Les mêmes règles, avec ces titres, dans cet ordre de révélation : le
     * choix de l'organisateur dans l'assistant (#281).
     *
     * @param list<string> $titles
     */
    public function withTitles(array $titles): self
    {
        return new self($this->duels, $this->teams, $this->betting, $titles);
    }

    /** Les mêmes règles, sans ce titre-là (#173). */
    public function withoutTitle(string $title): self
    {
        return new self($this->duels, $this->teams, $this->betting, \array_values(\array_diff($this->titles, [$title])));
    }

    /**
     * Les mêmes règles, avec ce titre révélé juste avant `$before` ; en
     * dernier si `$before` n'est pas décerné (#173). Un titre déjà là ne
     * bouge pas.
     */
    public function withTitle(string $title, string $before): self
    {
        if (\in_array($title, $this->titles, true)) {
            return $this;
        }

        $titles = $this->titles;
        $at = \array_search($before, $titles, true);
        \array_splice($titles, false === $at ? \count($titles) : $at, 0, [$title]);

        return new self($this->duels, $this->teams, $this->betting, $titles);
    }

    /**
     * @param array<array-key, mixed> $data ce que `toArray()` a écrit
     *
     * @throws InvalidRules si une valeur manque ou n'a pas le bon type
     */
    public static function fromArray(array $data): self
    {
        $duels = self::section($data, 'duels');
        $teams = self::section($data, 'teams');
        $betting = self::section($data, 'betting');
        $rewards = self::section($betting, 'rewards');

        return new self(
            new DuelsConfig(self::int($duels, 'legs_to_win'), Scale::inReadingOrder(self::int($duels, 'legs_to_win'), self::scale($duels)), self::int($duels, 'fixed_match_penalty')),
            new TeamsConfig(self::int($teams, 'size'), self::int($teams, 'legs_to_win'), Scale::inReadingOrder(self::int($teams, 'legs_to_win'), self::scale($teams))),
            new BettingConfig(
                self::int($betting, 'starting_tokens'),
                self::float($betting, 'max_stake_ratio'),
                self::int($betting, 'house_seed'),
                new RewardsConfig(
                    self::int($rewards, 'duel_won'),
                    self::int($rewards, 'team_match_won'),
                    self::int($rewards, 'game_approved'),
                    self::int($rewards, 'best_game'),
                ),
            ),
            self::titles($data),
        );
    }

    /**
     * @return array{
     *     duels: array{legs_to_win: int, points: array<string, int>, fixed_match_penalty: int},
     *     teams: array{size: int, legs_to_win: int, points: array<string, int>},
     *     betting: array{starting_tokens: int, max_stake_ratio: float, house_seed: int, rewards: array{duel_won: int, team_match_won: int, game_approved: int, best_game: int}},
     *     titles: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'duels' => [
                'legs_to_win' => $this->duels->legsToWin,
                'points' => $this->duels->points,
                'fixed_match_penalty' => $this->duels->fixedMatchPenalty,
            ],
            'teams' => [
                'size' => $this->teams->size,
                'legs_to_win' => $this->teams->legsToWin,
                'points' => $this->teams->points,
            ],
            'betting' => [
                'starting_tokens' => $this->betting->startingTokens,
                'max_stake_ratio' => $this->betting->maxStakeRatio,
                'house_seed' => $this->betting->houseSeed,
                'rewards' => [
                    'duel_won' => $this->betting->rewards->duelWon,
                    'team_match_won' => $this->betting->rewards->teamMatchWon,
                    'game_approved' => $this->betting->rewards->gameApproved,
                    'best_game' => $this->betting->rewards->bestGame,
                ],
            ],
            'titles' => $this->titles,
        ];
    }

    /**
     * @param array<array-key, mixed> $points
     */
    private static function refuseAScaleThatMissesItsFormat(string $format, int $legsToWin, array $points): void
    {
        if ($legsToWin < 1) {
            throw new InvalidRules(\sprintf('Les %s se gagnent en une manche au moins.', $format));
        }

        $mismatches = Scale::mismatches($legsToWin, $points);

        if ([] !== $mismatches) {
            throw new InvalidRules(\sprintf('Le barème des %s doit avoir une ligne par score possible en %d manches gagnantes, et aucune autre. En cause : %s.', $format, $legsToWin, \implode(', ', $mismatches)));
        }
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function section(array $data, string $key): array
    {
        $section = $data[$key] ?? null;

        return \is_array($section) ? $section : throw new InvalidRules(\sprintf('Les règles n\'ont pas de section « %s ».', $key));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        return \is_int($value) ? $value : throw new InvalidRules(\sprintf('La règle « %s » doit être un nombre entier.', $key));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function float(array $data, string $key): float
    {
        $value = $data[$key] ?? null;

        // `json_encode(0.2)` se relit en flottant, mais `1.0` se relit `1`.
        return \is_int($value) || \is_float($value) ? (float) $value : throw new InvalidRules(\sprintf('La règle « %s » doit être un nombre.', $key));
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private static function titles(array $data): array
    {
        $titles = $data['titles'] ?? null;

        if (!\is_array($titles)) {
            throw new InvalidRules('Les règles ne disent pas quels titres décerner.');
        }

        foreach ($titles as $title) {
            if (!\is_string($title)) {
                throw new InvalidRules('Chaque titre se nomme par sa clé.');
            }
        }

        return \array_values($titles);
    }

    /**
     * @param array<array-key, mixed> $section
     *
     * @return array<string, int>
     */
    private static function scale(array $section): array
    {
        $points = $section['points'] ?? null;

        if (!\is_array($points)) {
            throw new InvalidRules('Un barème manque.');
        }

        $scale = [];

        foreach ($points as $score => $value) {
            if (!\is_int($value)) {
                throw new InvalidRules(\sprintf('Le score « %s » doit valoir un nombre entier de points.', $score));
            }

            $scale[(string) $score] = $value;
        }

        return $scale;
    }
}
