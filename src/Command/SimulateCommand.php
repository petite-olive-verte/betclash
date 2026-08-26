<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Duels\Domain\Exception\PairingImpossible;
use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\SimulationReport;
use App\Module\Duels\Domain\Standing;
use App\Module\Duels\Domain\SwissSimulation;
use App\Shared\Config\BetclashConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Joue une édition sur le papier, sans base ni participant réel, pour choisir
 * les paramètres avant le jour J (doc/08-appariement-suisse.md §7) : combien
 * de jeux au catalogue, combien de terrains, combien de tours tiennent sans
 * relâcher la moindre contrainte.
 *
 * `--runs` rejoue la même édition sur autant de seeds consécutifs : c'est là
 * qu'on voit si un catalogue tient toujours ou seulement une fois sur deux.
 */
#[AsCommand(
    name: 'betclash:simulate',
    description: "Simule les tours d'une édition et vérifie l'appariement suisse",
)]
final class SimulateCommand extends Command
{
    public function __construct(private readonly BetclashConfig $config)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('players', null, InputOption::VALUE_REQUIRED, 'Nombre de joueurs', '24')
            ->addOption('rounds', null, InputOption::VALUE_REQUIRED, 'Nombre de tours', (string) $this->config->duels->rounds)
            ->addOption('games', null, InputOption::VALUE_REQUIRED, 'Nombre de jeux au catalogue', '8')
            ->addOption('tables', null, InputOption::VALUE_REQUIRED, 'Terrains par jeu', '2')
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, 'Premier seed du tirage', '1')
            ->addOption('runs', null, InputOption::VALUE_REQUIRED, 'Nombre de seeds consécutifs à jouer', '1')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $players = self::intOption($input, 'players');
        $rounds = self::intOption($input, 'rounds');
        $games = self::intOption($input, 'games');
        $tables = self::intOption($input, 'tables');
        $seed = self::intOption($input, 'seed');
        $runs = self::intOption($input, 'runs');

        if ($players < 2 || $rounds < 1 || $games < 1 || $tables < 1 || $runs < 1) {
            $io->error('Chaque paramètre doit être positif, et il faut au moins deux joueurs.');

            return Command::INVALID;
        }

        $io->title(\sprintf('%d joueurs · %d tours · %d jeux à %d terrain(s) · %d seed(s)', $players, $rounds, $games, $tables, $runs));

        $catalogue = self::catalogue($games, $tables);
        $field = self::field($players);

        $relaxed = 0;
        $failed = 0;
        $violations = [];
        $slowestMs = 0.0;
        $last = null;

        for ($run = 0; $run < $runs; ++$run) {
            $started = \hrtime(true);

            try {
                $last = SwissSimulation::run($field, $catalogue, $rounds, $seed + $run, $this->config->duels);
            } catch (PairingImpossible $impossible) {
                ++$failed;
                $io->warning(\sprintf('Seed %d : %s', $seed + $run, $impossible->getMessage()));

                continue;
            }

            $slowestMs = \max($slowestMs, (\hrtime(true) - $started) / 1_000_000);

            if ([] !== $last->relaxationCounts()) {
                ++$relaxed;
            }

            foreach ($last->violations as $violation) {
                $violations[] = \sprintf('Seed %d — %s', $seed + $run, $violation);
            }
        }

        if (1 === $runs && null !== $last) {
            $this->detail($io, $last);
        }

        $io->section('Bilan');
        $io->definitionList(
            ['Éditions jouées' => \sprintf('%d', $runs - $failed)],
            ['Sans aucune relaxation' => \sprintf('%d sur %d', $runs - $failed - $relaxed, $runs)],
            ['Appariements impossibles' => (string) $failed],
            ['Édition la plus lente' => \sprintf('%.1f ms', $slowestMs)],
        );

        if ([] !== $violations) {
            $io->error(\sprintf('%d contrainte(s) cassée(s) sans être déclarée(s) :', \count($violations)));
            $io->listing(\array_slice($violations, 0, 20));

            return Command::FAILURE;
        }

        if ($failed > 0) {
            $io->error('Le catalogue ne suffit pas : ajoute des jeux ou des terrains.');

            return Command::FAILURE;
        }

        if ($relaxed > 0) {
            $io->warning(\sprintf('%d édition(s) sur %d ont dû relâcher une contrainte — c\'est dit, mais c\'est serré.', $relaxed, $runs));

            return Command::SUCCESS;
        }

        $io->success('Toutes les éditions tiennent sans relâcher la moindre contrainte.');

        return Command::SUCCESS;
    }

    /** Le détail tour par tour, quand on n'en joue qu'un seul. */
    private function detail(SymfonyStyle $io, SimulationReport $report): void
    {
        foreach ($report->rounds as $round) {
            $io->section(\sprintf('Tour %d', $round->number));
            $io->table(
                ['Jeu', 'Terrain', 'Duel', 'Écart de rang', 'Relaxations'],
                \array_map(
                    static fn (PairedDuel $duel): array => [
                        $duel->gameId,
                        (string) $duel->table,
                        \sprintf('%s — %s', $duel->a, $duel->b),
                        (string) $round->rankDistance($duel),
                        \implode(', ', \array_map(static fn (\BackedEnum $relaxation): string => $relaxation->value, $duel->relaxations)),
                    ],
                    $round->pairing->duels,
                ),
            );

            if (null !== $round->pairing->bye) {
                $io->text(\sprintf('Bye : %s', $round->pairing->bye));
            }

            foreach ($round->pairing->warnings as $warning) {
                $io->text(\sprintf('<comment>%s</comment>', $warning));
            }
        }

        $io->section('Classement final');
        $io->table(
            ['Rang', 'Joueur', 'Points', 'Buchholz', 'Manches'],
            \array_map(
                static fn (int $index, Standing $standing): array => [
                    (string) ($index + 1),
                    $standing->participantId,
                    (string) $standing->points,
                    (string) $standing->buchholz,
                    \sprintf('%+d', $standing->legsDiff),
                ],
                \array_keys($report->standings),
                $report->standings,
            ),
        );
    }

    /** @return list<string> */
    private static function field(int $players): array
    {
        return \array_map(static fn (int $i): string => \sprintf('Joueur %02d', $i), \range(1, $players));
    }

    /** @return array<string, int> */
    private static function catalogue(int $games, int $tables): array
    {
        return \array_combine(
            \array_map(static fn (int $i): string => \sprintf('Jeu %02d', $i), \range(1, $games)),
            \array_fill(0, $games, $tables),
        );
    }

    private static function intOption(InputInterface $input, string $name): int
    {
        $value = $input->getOption($name);

        return \is_numeric($value) ? (int) $value : 0;
    }
}
