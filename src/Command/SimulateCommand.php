<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\PlayerRoundRobin;
use App\Module\Duels\Domain\Relaxation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Pose la journée sur le papier, sans base ni participant réel, pour la
 * dimensionner avant le jour J (doc/08-appariement-suisse.md §7).
 *
 * Depuis MVP-13d (#133), la journée est **un tour par jeu**, et la rotation des
 * adversaires avance d'un cran d'un jeu au suivant. Elle imprime donc le samedi
 * entier — qui affronte qui à chaque jeu, qui tient le joker — puis son
 * arithmétique. Ce qu'on vient y chercher : combien de duels la salle doit
 * enchaîner, et ce que le catalogue répète quand il dépasse le cercle.
 *
 * Il n'y a ni seed ni tirage : le cercle est déterministe, et la simulation ne
 * fournit aucun tirage au joker — le domaine prend alors le premier candidat
 * (#135). Deux appels rendent donc la même journée.
 */
#[AsCommand(
    name: 'betclash:simulate',
    description: 'Pose la journée du samedi, un tour par jeu, et son arithmétique',
)]
final class SimulateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('players', null, InputOption::VALUE_REQUIRED, 'Nombre de joueurs', '10')
            // Le catalogue borne les jeux, et donc les tours : un jeu, un tour
            // (#133). Huit, comme le catalogue de l'Olympiade
            // (doc/13-tickets.md §2).
            ->addOption('games', null, InputOption::VALUE_REQUIRED, 'Nombre de jeux de duel au catalogue', '8')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $players = self::intOption($input, 'players');
        $games = self::intOption($input, 'games');

        if ($players < 2 || $games < 1) {
            $io->error('Il faut au moins deux joueurs et un jeu.');

            return Command::INVALID;
        }

        $field = self::field($players);
        $rounds = $this->day($field, $games);

        $io->title(\sprintf('%d joueurs · %d jeu%s au catalogue', $players, $games, $games > 1 ? 'x' : ''));

        // La journée d'abord : c'est ce qu'on vient voir, et les totaux ne se
        // lisent qu'une fois qu'on l'a sous les yeux.
        $this->detail($io, $rounds);

        $rematches = 0;
        $jokers = 0;

        foreach ($rounds as $round) {
            $counts = $round->relaxationCounts();
            $rematches += $counts[Relaxation::Rematch->value] ?? 0;
            $jokers += \count(\array_filter($round->duels, static fn (PairedDuel $duel): bool => $duel->isJoker()));
        }

        // À effectif impair, le tour compte un duel de plus qu'une simple
        // division : la place vide est pourvue, et le duel joker s'enchaîne sur
        // le terrain comme les autres (#135).
        $perRound = (int) \ceil($players / 2);

        $io->section('Le samedi');
        $io->definitionList(
            ['Tours' => (string) $games],
            ['Duels' => (string) ($games * $perRound)],
            ['Duels joker' => (string) $jokers],
            ['Revanches' => \sprintf('%d — le cercle compte %d tours', $rematches, PlayerRoundRobin::circleLength($players))],
        );

        $io->success(\sprintf(
            'Un jeu donne un tour, et l\'adversaire tourne d\'un jeu au suivant : %d duels s\'enchaînent sur le terrain de chaque jeu.',
            $perRound,
        ));

        return Command::SUCCESS;
    }

    /**
     * La journée : un tour par jeu, le cran de la rotation avançant avec le
     * catalogue, et les revanches déclarées quand le cercle boucle.
     *
     * Les adversaires déjà rencontrés s'accumulent d'un tour au suivant, comme
     * `GenerateRound` les accumule sur la partie.
     *
     * @param list<string> $field
     *
     * @return list<Pairing>
     */
    private function day(array $field, int $games): array
    {
        $rounds = [];
        $opponents = [];
        $jokers = [];

        for ($rank = 0; $rank < $games; ++$rank) {
            $round = PlayerRoundRobin::round($field, $rank, $opponents, $jokers);
            $rounds[] = $round;

            foreach ($round->duels as $duel) {
                // La place vide est pourvue depuis #135 : `round()` rend des
                // duels à deux camps, joker compris.
                \assert(null !== $duel->b);

                // Un duel joker est une rencontre comme une autre, et le compte
                // des jokers porte sur celui qui **tient** le rôle (#135).
                $opponents[$duel->a][] = $duel->b;
                $opponents[$duel->b][] = $duel->a;

                if (null !== $duel->joker) {
                    $jokers[] = $duel->joker;
                }
            }
        }

        return $rounds;
    }

    /**
     * Les tours de la journée : qui passe quand, qui a le joker, et ce que la
     * rotation a dû relâcher.
     *
     * @param list<Pairing> $rounds
     */
    private function detail(SymfonyStyle $io, array $rounds): void
    {
        foreach ($rounds as $index => $round) {
            // Le même nombre des deux côtés, et c'est le propos : un jeu donne
            // un tour, donc le tour n se joue au jeu n (#133).
            $number = $index + 1;

            $io->section(\sprintf('Tour %d · jeu %d', $number, $number));
            $io->table(
                ['Passage', 'Duel', 'Relâché'],
                \array_map(
                    static fn (PairedDuel $duel): array => [
                        (string) $duel->position,
                        \sprintf(
                            '%s — %s%s',
                            $duel->a,
                            $duel->b,
                            $duel->isJoker() ? \sprintf(' (joker : %s)', $duel->joker) : '',
                        ),
                        \implode(', ', $duel->relaxationValues()),
                    ],
                    $round->duels,
                ),
            );

            foreach ($round->warnings as $warning) {
                $io->text(\sprintf('⚠️  %s', $warning));
            }
        }
    }

    /** @return list<string> */
    private static function field(int $players): array
    {
        return \array_map(static fn (int $i): string => \sprintf('Joueur %02d', $i), \range(1, $players));
    }

    private static function intOption(InputInterface $input, string $name): int
    {
        $value = $input->getOption($name);

        return \is_numeric($value) ? (int) $value : 0;
    }
}
