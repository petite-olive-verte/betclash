<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\PairingImpossible;

/**
 * L'appariement suisse à double contrainte (doc/08-appariement-suisse.md §3) :
 * niveau proche, jamais le même adversaire, jamais le même jeu — et pas plus
 * de duels simultanés sur un jeu qu'il n'a de terrains.
 *
 * Glouton avec retour arrière : on prend le premier joueur du classement, on
 * lui cherche l'adversaire le plus proche possible puis un jeu neuf pour les
 * deux, et on descend. Si la descente échoue, on remonte essayer la suite. À
 * l'échelle de l'Olympiade (≤ 40 joueurs, ~8 jeux) c'est immédiat, et ça reste
 * explicable au commissaire.
 *
 * Quand plus rien ne tient, on relâche les contraintes une par une dans
 * l'ordre du §4 — jamais en silence : chaque duel porte les siennes.
 *
 * Domaine pur : ni base, ni framework, ni horloge. Le seed remplace l'aléa,
 * donc deux appels identiques rendent le même tour.
 */
final class SwissPairing
{
    /**
     * Le budget de retour arrière du §3. Au-delà, on passe au cran de
     * relaxation suivant plutôt que de tourner.
     */
    private const int MAX_BACKTRACKS = 10_000;

    /** Le dernier cran de l'échelle de relaxation : tout est permis. */
    private const int FULLY_RELAXED = 3;

    private int $backtracks = 0;

    private function __construct(private readonly PairingInput $input)
    {
    }

    public static function pair(PairingInput $input): Pairing
    {
        return (new self($input))->run();
    }

    private function run(): Pairing
    {
        $players = $this->rankedPlayers();
        $warnings = [];
        $bye = null;

        if (0 !== \count($players) % 2) {
            $bye = $this->pickBye($players);
            if (\in_array($bye, $this->input->pastByes, true)) {
                $warnings[] = 'Tous les joueurs ont déjà eu un bye : le dernier du classement en reçoit un second.';
            }
            $players = \array_values(\array_filter($players, static fn (string $player): bool => $player !== $bye));
        }

        $duels = \intdiv(\count($players), 2);
        if ($this->input->totalTables() < $duels) {
            throw new PairingImpossible(\sprintf('Le catalogue offre %d terrain(s) pour %d duel(s) : il en manque %d.', $this->input->totalTables(), $duels, $duels - $this->input->totalTables()));
        }

        for ($level = 0; $level <= self::FULLY_RELAXED; ++$level) {
            $this->backtracks = 0;
            $paired = $this->solve($players, [], [], $level);

            if (null !== $paired) {
                return new Pairing($paired, $bye, [...$warnings, ...self::summarise($paired)]);
            }
        }

        throw new PairingImpossible(\sprintf('Aucun appariement de %d joueurs ne tient, même toutes contraintes relâchées.', \count($players)));
    }

    /**
     * Les joueurs dans l'ordre du classement (§6) : points, Buchholz,
     * différence de manches, puis l'aléa seedé. Au premier tour tout est à
     * zéro, donc seul l'aléa parle — et il est reproductible.
     *
     * @return list<string>
     */
    private function rankedPlayers(): array
    {
        $standings = $this->input->standings;

        \usort($standings, $this->compareStandings(...));

        return \array_map(static fn (Standing $standing): string => $standing->participantId, $standings);
    }

    /**
     * Le départage du §6 : points, Buchholz, différence de manches, puis
     * l'aléa seedé — qui, au premier tour, est le seul à parler.
     */
    private function compareStandings(Standing $left, Standing $right): int
    {
        if ($left->points !== $right->points) {
            return $right->points <=> $left->points;
        }

        if ($left->buchholz !== $right->buchholz) {
            return $right->buchholz <=> $left->buchholz;
        }

        if ($left->legsDiff !== $right->legsDiff) {
            return $right->legsDiff <=> $left->legsDiff;
        }

        return $this->noise($left->participantId) <=> $this->noise($right->participantId);
    }

    /**
     * Le bye va au dernier joueur du classement qui n'en a pas encore eu — on
     * remonte depuis le bas. Si tout le monde en a eu un, il retombe sur le
     * dernier, et l'appelant le signale.
     *
     * @param list<string> $players
     */
    private function pickBye(array $players): string
    {
        for ($i = \count($players) - 1; $i >= 0; --$i) {
            if (!\in_array($players[$i], $this->input->pastByes, true)) {
                return $players[$i];
            }
        }

        return $players[\count($players) - 1];
    }

    /**
     * Le cœur récursif. `$remaining` est trié par rang, donc son premier
     * élément est le joueur à servir et les suivants sont déjà rangés du plus
     * proche au plus lointain : c'est le « flottement » du système suisse.
     *
     * @param list<string>       $remaining
     * @param list<PairedDuel>   $duels
     * @param array<string, int> $usage     jeu => terrains déjà occupés dans ce tour
     *
     * @return list<PairedDuel>|null null quand cette branche ne mène nulle part
     */
    private function solve(array $remaining, array $duels, array $usage, int $level): ?array
    {
        if ([] === $remaining) {
            return $duels;
        }

        if ($this->backtracks > self::MAX_BACKTRACKS) {
            return null;
        }

        $a = $remaining[0];
        $rest = \array_slice($remaining, 1);

        foreach ($rest as $index => $b) {
            $rematch = \in_array($b, $this->input->opponentsOf($a), true);
            if ($rematch && $level < Relaxation::Rematch->rung()) {
                continue;
            }

            $others = $rest;
            unset($others[$index]);
            $others = \array_values($others);

            foreach ($this->playableGames($a, $b, $usage, $level) as [$gameId, $relaxation]) {
                $relaxations = \array_values(\array_filter([$rematch ? Relaxation::Rematch : null, $relaxation]));
                $table = ($usage[$gameId] ?? 0) + 1;

                $found = $this->solve(
                    $others,
                    [...$duels, new PairedDuel($a, $b, $gameId, $table, $relaxations)],
                    [...$usage, $gameId => $table],
                    $level,
                );

                if (null !== $found) {
                    return $found;
                }

                if (++$this->backtracks > self::MAX_BACKTRACKS) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Les jeux ouverts à ce duel, du moins relâché au plus relâché, puis du
     * moins occupé au plus occupé — ce qui répartit les duels sur les terrains
     * — et l'aléa seedé pour départager.
     *
     * @param array<string, int> $usage
     *
     * @return list<array{string, Relaxation|null}>
     */
    private function playableGames(string $a, string $b, array $usage, int $level): array
    {
        $playedByA = $this->input->gamesOf($a);
        $playedByB = $this->input->gamesOf($b);
        $candidates = [];

        foreach ($this->input->gameCapacity as $gameId => $capacity) {
            $taken = $usage[$gameId] ?? 0;
            if ($taken >= $capacity) {
                continue;
            }

            $seenBy = (int) \in_array($gameId, $playedByA, true) + (int) \in_array($gameId, $playedByB, true);
            $relaxation = match ($seenBy) {
                0 => null,
                1 => Relaxation::GamePlayedByOne,
                default => Relaxation::GamePlayedByBoth,
            };

            if (null !== $relaxation && $relaxation->rung() > $level) {
                continue;
            }

            $candidates[] = ['relaxed' => $seenBy, 'taken' => $taken, 'noise' => $this->noise($gameId), 'game' => $gameId, 'relaxation' => $relaxation];
        }

        \usort($candidates, static function (array $left, array $right): int {
            if ($left['relaxed'] !== $right['relaxed']) {
                return $left['relaxed'] <=> $right['relaxed'];
            }

            if ($left['taken'] !== $right['taken']) {
                return $left['taken'] <=> $right['taken'];
            }

            return $left['noise'] <=> $right['noise'];
        });

        return \array_map(static fn (array $candidate): array => [$candidate['game'], $candidate['relaxation']], $candidates);
    }

    /**
     * L'aléa du tirage, remplacé par une empreinte du seed et de la clé : même
     * seed, même ordre, donc même tour à chaque exécution.
     */
    private function noise(string $key): int
    {
        return \crc32($this->input->seed.'|'.$key);
    }

    /**
     * Les relaxations traduites en phrases pour l'écran de génération (§4).
     *
     * @param list<PairedDuel> $duels
     *
     * @return list<string>
     */
    private static function summarise(array $duels): array
    {
        $counts = [];
        foreach ($duels as $duel) {
            foreach ($duel->relaxations as $relaxation) {
                $counts[$relaxation->value] = ($counts[$relaxation->value] ?? 0) + 1;
            }
        }

        $warnings = [];
        foreach (Relaxation::cases() as $relaxation) {
            if (isset($counts[$relaxation->value])) {
                $warnings[] = $relaxation->label($counts[$relaxation->value]);
            }
        }

        return $warnings;
    }
}
