<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Shared\Config\DuelsConfig;

/**
 * Joue une édition entière sur le papier : apparie chaque tour, tire un
 * résultat, met le classement à jour, recommence — et vérifie à chaque tour
 * que les invariants du §1 tiennent.
 *
 * C'est le banc d'essai de `SwissPairing` (doc/08-appariement-suisse.md §7) :
 * il sert aux tests de propriété comme à `betclash:simulate`, qui laisse
 * explorer les paramètres d'une édition avant le jour J.
 *
 * Domaine pur et déterministe : le seed pilote l'appariement **et** les
 * résultats, donc deux simulations de même seed sont identiques.
 */
final class SwissSimulation
{
    /** @var array<string, int> */
    private array $points = [];

    /** @var array<string, int> */
    private array $legsDiff = [];

    /** @var array<string, list<string>> */
    private array $pastOpponents = [];

    /** @var array<string, list<string>> */
    private array $pastGames = [];

    /** @var list<string> */
    private array $pastByes = [];

    /** @var list<string> */
    private array $violations = [];

    /**
     * @param list<string>       $players
     * @param array<string, int> $gameCapacity
     */
    private function __construct(
        private readonly array $players,
        private readonly array $gameCapacity,
        private readonly DuelsConfig $duels,
        private readonly int $seed,
    ) {
        foreach ($players as $player) {
            $this->points[$player] = 0;
            $this->legsDiff[$player] = 0;
            $this->pastOpponents[$player] = [];
            $this->pastGames[$player] = [];
        }
    }

    /**
     * @param list<string>       $players
     * @param array<string, int> $gameCapacity
     */
    public static function run(array $players, array $gameCapacity, int $rounds, int $seed, DuelsConfig $duels): SimulationReport
    {
        return (new self($players, $gameCapacity, $duels, $seed))->play($rounds);
    }

    private function play(int $rounds): SimulationReport
    {
        $played = [];

        for ($round = 1; $round <= $rounds; ++$round) {
            $standings = $this->standings();
            $pairing = SwissPairing::pair(new PairingInput(
                $standings,
                $this->gameCapacity,
                $this->pastOpponents,
                $this->pastGames,
                $this->pastByes,
                $this->seed,
            ));

            $this->inspect($pairing, $round);
            $this->record($pairing, $round);

            $played[] = new SimulatedRound($round, $standings, $pairing);
        }

        return new SimulationReport($played, $this->standings(), $this->violations);
    }

    /**
     * Le classement au moment où l'on apparie. Le Buchholz est recalculé ici :
     * la somme des points des adversaires rencontrés (§6).
     *
     * @return list<Standing>
     */
    private function standings(): array
    {
        $standings = [];
        foreach ($this->players as $player) {
            $buchholz = 0;
            foreach ($this->pastOpponents[$player] as $opponent) {
                $buchholz += $this->points[$opponent];
            }

            $standings[] = new Standing($player, $this->points[$player], $buchholz, $this->legsDiff[$player]);
        }

        \usort($standings, static function (Standing $left, Standing $right): int {
            if ($left->points !== $right->points) {
                return $right->points <=> $left->points;
            }

            if ($left->buchholz !== $right->buchholz) {
                return $right->buchholz <=> $left->buchholz;
            }

            if ($left->legsDiff !== $right->legsDiff) {
                return $right->legsDiff <=> $left->legsDiff;
            }

            return \strcmp($left->participantId, $right->participantId);
        });

        return $standings;
    }

    /**
     * Les invariants du §1, vérifiés tour par tour. Une contrainte relâchée
     * **et déclarée** n'est pas une violation : c'est le contrat du §4.
     */
    private function inspect(Pairing $pairing, int $round): void
    {
        $seen = [];
        $usage = [];

        foreach ($pairing->duels as $duel) {
            foreach ([$duel->a, $duel->b] as $player) {
                if (isset($seen[$player])) {
                    $this->violations[] = \sprintf('Tour %d : %s joue deux fois.', $round, $player);
                }
                $seen[$player] = true;

                if (\in_array($duel->gameId, $this->pastGames[$player], true) && [] === $duel->relaxations) {
                    $this->violations[] = \sprintf('Tour %d : %s rejoue %s sans que ce soit déclaré.', $round, $player, $duel->gameId);
                }
            }

            if (\in_array($duel->b, $this->pastOpponents[$duel->a], true) && !$duel->isRematch()) {
                $this->violations[] = \sprintf('Tour %d : %s et %s se retrouvent sans que ce soit déclaré.', $round, $duel->a, $duel->b);
            }

            $usage[$duel->gameId] = ($usage[$duel->gameId] ?? 0) + 1;
            if ($usage[$duel->gameId] > $this->gameCapacity[$duel->gameId]) {
                $this->violations[] = \sprintf('Tour %d : %s accueille plus de duels que de terrains.', $round, $duel->gameId);
            }
        }

        if (null !== $pairing->bye) {
            if (isset($seen[$pairing->bye])) {
                $this->violations[] = \sprintf('Tour %d : %s a un bye et un duel.', $round, $pairing->bye);
            }
            if (\in_array($pairing->bye, $this->pastByes, true) && $pairing->isClean()) {
                $this->violations[] = \sprintf('Tour %d : %s reçoit un second bye sans que ce soit déclaré.', $round, $pairing->bye);
            }
            $seen[$pairing->bye] = true;
        }

        if (\count($seen) !== \count($this->players)) {
            $this->violations[] = \sprintf('Tour %d : %d joueurs sur %d sont servis.', $round, \count($seen), \count($this->players));
        }
    }

    /**
     * Tire un résultat pour chaque duel et met classement et historique à
     * jour. Le vainqueur et le score sortent du seed : rien d'aléatoire.
     */
    private function record(Pairing $pairing, int $round): void
    {
        foreach ($pairing->duels as $duel) {
            $draw = \crc32(\sprintf('%d|%d|%s|%s', $this->seed, $round, $duel->a, $duel->b));
            [$winner, $loser] = 0 === $draw % 2 ? [$duel->a, $duel->b] : [$duel->b, $duel->a];
            $legsLost = 0 === $draw % 3 ? $this->duels->legsToWin - 1 : 0;

            $this->points[$winner] += $this->duels->pointsFor($this->duels->legsToWin, $legsLost);
            $this->points[$loser] += $this->duels->pointsFor($legsLost, $this->duels->legsToWin);
            $this->legsDiff[$winner] += $this->duels->legsToWin - $legsLost;
            $this->legsDiff[$loser] -= $this->duels->legsToWin - $legsLost;

            $this->pastOpponents[$duel->a][] = $duel->b;
            $this->pastOpponents[$duel->b][] = $duel->a;
            $this->pastGames[$duel->a][] = $duel->gameId;
            $this->pastGames[$duel->b][] = $duel->gameId;
        }

        if (null !== $pairing->bye) {
            // Le bye compte comme une victoire 2–0 : c'est le barème qui le dit,
            // pas une constante de plus (doc/08-appariement-suisse.md §1).
            $this->points[$pairing->bye] += $this->duels->pointsFor($this->duels->legsToWin, 0);
            $this->legsDiff[$pairing->bye] += $this->duels->legsToWin;
            $this->pastByes[] = $pairing->bye;
        }
    }
}
