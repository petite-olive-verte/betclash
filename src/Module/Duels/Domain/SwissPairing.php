<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\PairingImpossible;

/**
 * L'appariement suisse (doc/08-appariement-suisse.md §3) : niveau proche,
 * jamais le même adversaire, un bye au plus par joueur.
 *
 * Il ne choisit **que les adversaires**. Depuis MVP-13b (#99), un tour se joue
 * à un seul jeu, celui que le desk a choisi : l'appariement n'a plus de jeu à
 * distribuer, et les duels qu'il pose s'enchaînent sur le terrain dans l'ordre
 * où il les pose — d'où leur `position`.
 *
 * Glouton avec retour arrière : on prend le premier joueur du classement, on
 * lui cherche l'adversaire le plus proche possible, et on descend. Si la
 * descente échoue, on remonte essayer la suite. À l'échelle de l'Olympiade
 * (≤ 40 joueurs) c'est immédiat, et ça reste explicable au commissaire.
 *
 * Quand plus rien ne tient, on repasse en autorisant la revanche — jamais en
 * silence : le duel la porte (§4).
 *
 * Domaine pur : ni base, ni framework, ni horloge. Le seed remplace l'aléa,
 * donc deux appels identiques rendent le même tour.
 */
final class SwissPairing
{
    /**
     * Le budget de retour arrière du §3. Au-delà, on repasse en relâchant la
     * revanche plutôt que de tourner.
     */
    private const int MAX_BACKTRACKS = 10_000;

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

        // Deux passes : la première refuse toute revanche, la seconde les
        // accepte en les déclarant (§4). Une paire de plus à relâcher un jour
        // ajoute une passe, pas une mécanique.
        foreach ([false, true] as $rematchAllowed) {
            $this->backtracks = 0;
            $paired = $this->solve($players, [], $rematchAllowed);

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
     * La position d'un duel est son rang dans la file, donc le nombre de duels
     * déjà posés plus un : les mieux classés passent en premier.
     *
     * @param list<string>     $remaining
     * @param list<PairedDuel> $duels
     *
     * @return list<PairedDuel>|null null quand cette branche ne mène nulle part
     */
    private function solve(array $remaining, array $duels, bool $rematchAllowed): ?array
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
            if ($rematch && !$rematchAllowed) {
                continue;
            }

            $others = $rest;
            unset($others[$index]);

            $found = $this->solve(
                \array_values($others),
                [...$duels, new PairedDuel($a, $b, \count($duels) + 1, $rematch ? [Relaxation::Rematch] : [])],
                $rematchAllowed,
            );

            if (null !== $found) {
                return $found;
            }

            if (++$this->backtracks > self::MAX_BACKTRACKS) {
                return null;
            }
        }

        return null;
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
