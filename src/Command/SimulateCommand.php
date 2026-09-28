<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Duels\Domain\PairedDuel;
use App\Module\Duels\Domain\Pairing;
use App\Module\Duels\Domain\PlayerRoundRobin;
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
 * Depuis MVP-13c (#123) il n'y a plus de paramètre à explorer : un jeu donne le
 * round-robin de son effectif, donc N−1 tours à effectif pair, N à effectif
 * impair, et N(N−1)/2 duels. Elle imprime donc **les tours du jeu** — leurs
 * passages, leurs jokers — puis l'arithmétique de la journée : le nombre de
 * duels qu'un jeu demande à la salle est précisément ce qui décide combien de
 * jeux la journée tient.
 *
 * Il n'y a ni seed ni tirage : le cercle est déterministe, deux appels rendent
 * le même round-robin.
 */
#[AsCommand(
    name: 'betclash:simulate',
    description: "Pose le round-robin d'un jeu et l'arithmétique de la journée",
)]
final class SimulateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('players', null, InputOption::VALUE_REQUIRED, 'Nombre de joueurs', '10')
            // Le nombre de jeux du catalogue : il ne borne plus les tours, il
            // borne les jeux (ADR-018 revu par #123). Huit, comme le catalogue
            // de l'Olympiade (doc/13-tickets.md §2).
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

        $rounds = PlayerRoundRobin::of(self::field($players));
        $duels = \count($rounds) * \intdiv($players, 2);
        $jokers = 0 === $players % 2 ? 0 : \count($rounds);

        $io->title(\sprintf('%d joueurs · %d jeu%s au catalogue', $players, $games, $games > 1 ? 'x' : ''));

        // Le round-robin d'abord : c'est ce qu'on vient voir, et les totaux ne
        // se lisent qu'une fois qu'on a la journée sous les yeux.
        $this->detail($io, $rounds);

        $io->section('Un jeu');
        $io->definitionList(
            ['Tours' => (string) \count($rounds)],
            ['Duels' => (string) $duels],
            ['Jokers' => \sprintf('%d (un par tour, donc un par joueur)', $jokers)],
        );

        $io->section('Le catalogue entier');
        $io->definitionList(
            ['Tours' => \sprintf('%d', \count($rounds) * $games)],
            ['Duels' => \sprintf('%d', $duels * $games)],
        );

        $io->success(\sprintf(
            'Chaque joueur affronte les %d autres une fois par jeu, et les duels d\'un tour s\'enchaînent sur le terrain : c\'est ce chiffre-là qui dit combien de jeux la journée tient.',
            $players - 1,
        ));

        return Command::SUCCESS;
    }

    /**
     * Les tours du jeu : qui passe quand, et qui a le joker. C'est le corps de
     * la commande, pas une option — c'est le round-robin qu'on vient lire.
     *
     * @param list<Pairing> $rounds
     */
    private function detail(SymfonyStyle $io, array $rounds): void
    {
        foreach ($rounds as $index => $round) {
            $io->section(\sprintf('Tour %d', $index + 1));
            $io->table(
                ['Passage', 'Duel'],
                \array_map(
                    static fn (PairedDuel $duel): array => [
                        (string) $duel->position,
                        $duel->isJoker() ? \sprintf('%s — joker', $duel->a) : \sprintf('%s — %s', $duel->a, $duel->b),
                    ],
                    $round->duels,
                ),
            );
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
