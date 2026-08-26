<?php

declare(strict_types=1);

namespace App\Command;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Repository\EventRepository;
use App\Shared\Config\BetclashConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Charge l'évènement de référence décrit par `config/betclash.yaml`.
 * Rejouable : si l'évènement est déjà là, la commande ne touche à rien.
 */
#[AsCommand(
    name: 'betclash:seed',
    description: "Crée l'évènement de l'édition, son programme et son catalogue de jeux",
)]
final class SeedCommand extends Command
{
    public function __construct(
        private readonly OlympiadeFixtures $fixtures,
        private readonly EventRepository $events,
        private readonly BetclashConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $slug = $this->config->event->slug;

        $event = $this->events->findOneBySlug($slug);
        if (null !== $event) {
            $io->success(\sprintf('« %s » est déjà en base — code %s. Rien à faire.', $event->getName(), $event->getJoinCode()));

            return Command::SUCCESS;
        }

        $event = $this->fixtures->load();

        $io->success(\sprintf('« %s · %s » est prête.', $event->getName(), $event->getEdition()));
        $io->definitionList(
            ['Code de partie' => (string) $event->getJoinCode()],
            ['Phases' => (string) $event->getPhases()->count()],
            ['Jeux' => (string) OlympiadeFixtures::catalogueSize()],
        );

        return Command::SUCCESS;
    }
}
