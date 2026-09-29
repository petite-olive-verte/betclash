<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\UnplayedGames;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Faire avancer une partie de test jusqu'au stade demandé (MVP-27b, #118).
 *
 * Les joueurs entrent à la main, dans leurs fenêtres : la commande les attend,
 * puis lance la partie. Tout passe par les services, donc les messages partent
 * et Mercure repeint le mur et les téléphones.
 */
#[AsCommand(
    name: 'betclash:playtest:avance',
    description: 'Attend les joueurs, lance la partie de test et publie son premier tour',
)]
final class PlaytestAdvanceCommand extends Command
{
    /** Les deux stades, tels que le testeur les tape. */
    private const string STAGE_STARTED = 'lancee';

    private const string STAGE_FIRST_ROUND = 'tour1';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly ChangePhase $phases,
        private readonly RoundRepository $rounds,
        private readonly UnplayedGames $unplayedGames,
        private readonly GenerateRound $generate,
        private readonly PublishRound $publish,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie de test')
            ->addOption('stade', null, InputOption::VALUE_REQUIRED, 'lancee ou tour1', self::STAGE_STARTED)
            ->addOption('joueurs', null, InputOption::VALUE_REQUIRED, 'Combien de joueurs attendre, Arbitre compris', '6')
            ->addOption('attente', null, InputOption::VALUE_REQUIRED, "Le délai d'attente, en secondes", '600')
            ->addOption('intervalle', null, InputOption::VALUE_REQUIRED, 'Le temps entre deux lectures, en secondes', '1')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $code = self::text($input->getArgument('code'));
        $stage = self::text($input->getOption('stade'));

        if (!\in_array($stage, [self::STAGE_STARTED, self::STAGE_FIRST_ROUND], true)) {
            $io->error(\sprintf('Le stade « %s » n\'existe pas : lancee ou tour1.', $stage));

            return Command::FAILURE;
        }

        $event = $this->await(
            $io,
            $code,
            self::number($input->getOption('joueurs')),
            self::number($input->getOption('attente')),
            self::number($input->getOption('intervalle')),
        );

        if (!$event instanceof Event) {
            return Command::FAILURE;
        }

        if (EventStatus::Running === $event->getStatus()) {
            $io->writeln(' La partie est déjà lancée : on ne la relance pas.');
        } else {
            $this->phases->start($event);
            $io->success('La partie est lancée.');
        }

        return self::STAGE_FIRST_ROUND === $stage ? $this->publishFirstRound($io, $event) : Command::SUCCESS;
    }

    /**
     * `tour1` veut dire **le** tour 1, pas « un tour de plus » : un second tour
     * consommerait un jeu de plus — un jeu consommé ne se rend pas — et
     * écrirait des amorces de la maison qu'aucun `DELETE` ne défait
     * (doc/06-paris-et-cotes.md). La commande est donc rejouable sans dégât.
     *
     * Le jeu est le premier non joué du catalogue : le jour J c'est le desk qui
     * choisit (ADR-018), et une commande de répétition n'a pas à rejouer ce
     * geste.
     */
    private function publishFirstRound(SymfonyStyle $io, Event $event): int
    {
        if ($this->rounds->lastNumber($event) >= 1) {
            $io->writeln(' Un tour est déjà publié : on n\'en publie pas un second.');

            return Command::SUCCESS;
        }

        $obstacle = $this->unplayedGames->obstacle($event);

        if (null !== $obstacle) {
            $io->error($obstacle);

            return Command::FAILURE;
        }

        $game = $this->unplayedGames->of($event)[0];

        try {
            $preview = ($this->generate)($event, $game->id->toRfc4122());
            ($this->publish)($event, $preview);
        } catch (InvalidRound $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Le tour %d est publié — %s.', $preview->number, $preview->game->name));

        return Command::SUCCESS;
    }

    /**
     * Attendre l'effectif, puis rendre l'évènement **géré et frais**.
     *
     * Aucune entité ne traverse le `clear()` : sans lui Doctrine rendrait les
     * mêmes objets d'une lecture à l'autre et le compte ne bougerait jamais,
     * mais un `Event` détaché rendrait ensuite `ChangePhase::start()` muet —
     * l'objet en mémoire se dirait lancé, la ligne resterait `open`.
     */
    private function await(SymfonyStyle $io, string $code, int $wanted, int $timeout, int $interval): ?Event
    {
        $deadline = \microtime(true) + $timeout;
        $seen = -1;

        while (true) {
            $this->entityManager->clear();
            $event = $this->events->joinable($code);

            if (!$event instanceof Event) {
                $io->error(\sprintf('Aucune partie ouverte sous le code « %s ».', $code));

                return null;
            }

            $players = \count($this->participants->players($event));
            $spectators = \count($this->participants->lobby($event)) - $players;

            if ($players >= $wanted) {
                return $event;
            }

            // Une ligne par changement, pas une par lecture : dix minutes
            // d'attente ne doivent pas noyer la console.
            if ($players !== $seen) {
                $io->writeln(\sprintf(' %s…', $this->headcount($players, $wanted, $spectators)));
                $seen = $players;
            }

            if (\microtime(true) >= $deadline) {
                $io->error($this->shortfall($players, $wanted, $spectators));

                return null;
            }

            \sleep($interval);
        }
    }

    private function headcount(int $players, int $wanted, int $spectators): string
    {
        return \sprintf(
            '%d/%d joueurs%s',
            $players,
            $wanted,
            0 === $spectators ? '' : \sprintf(', %d spectateur%s', $spectators, $spectators > 1 ? 's' : ''),
        );
    }

    private function shortfall(int $players, int $wanted, int $spectators): string
    {
        $message = \sprintf('Délai dépassé : %s.', $this->headcount($players, $wanted, $spectators));

        // Le piège de la répétition : on coche « je regarde » par réflexe, et
        // le compte ne monte plus (doc/12-glossaire.md, « Spectateur »).
        return 0 === $spectators
            ? $message
            : $message.' Un spectateur parie et vote, mais n\'entre pas dans l\'appariement.';
    }

    /** Ce que la console rend est libre : on n'en garde que du texte. */
    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function number(mixed $value): int
    {
        return \is_numeric($value) ? (int) $value : 0;
    }
}
