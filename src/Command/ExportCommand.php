<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Admin\Service\ExportEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sortir une partie entière en JSON (MVP-26, #27).
 *
 * `doc/03-flow-partie.md` §9 la nomme `betclash:event:export` ; le plan MVP
 * écrit `betclash:export`, et c'est lui qui l'emporte jusqu'au 11 octobre.
 *
 * La partie se retrouve **quel que soit son statut** : `EventFinder` est la
 * porte des joueurs et refuse une partie finie ou archivée, or c'est
 * précisément là qu'on archive.
 *
 * Sans `--sortie`, le JSON part sur la sortie standard — de quoi le tuyauter
 * vers `jq` le lundi matin.
 */
#[AsCommand(
    name: 'betclash:export',
    description: 'Sort une partie entière en JSON, pour archivage',
)]
final class ExportCommand extends Command
{
    use FindsTheEvent;

    public function __construct(private readonly ExportEvent $export)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie')
            ->addOption('sortie', null, InputOption::VALUE_REQUIRED, 'Le fichier où écrire, au lieu de la sortie standard')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $event = $this->event($input, $io);

        if (null === $event) {
            return Command::FAILURE;
        }

        $json = \json_encode(
            ($this->export)($event),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        );

        $path = self::text($input->getOption('sortie'));

        if ('' === $path) {
            $output->writeln($json);

            return Command::SUCCESS;
        }

        if (false === \file_put_contents($path, $json."\n")) {
            $io->error(\sprintf('Impossible d\'écrire dans « %s ».', $path));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Partie « %s » exportée dans %s.', $event->getName(), $path));

        return Command::SUCCESS;
    }
}
