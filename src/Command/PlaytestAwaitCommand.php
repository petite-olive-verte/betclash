<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Organizer\Domain\SetupStep;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Attendre la partie qu'un organisateur est en train de créer à la main.
 *
 * `betclash:playtest` monte la partie à la place du testeur. Ici c'est
 * l'inverse : le testeur s'inscrit et déroule l'assistant dans sa fenêtre,
 * et la commande ne fait que guetter — une partie née après son lancement,
 * avec un organisateur, dont le lobby vient d'ouvrir. Elle n'écrit rien.
 *
 * `--format=shell` rend le résultat en `CLE=valeur`, une par ligne : c'est ce
 * que lit `bin/playtest-organisateur` pour ouvrir les fenêtres des joueurs.
 * La progression part sur la sortie d'erreur, pour que le script capture le
 * contrat seul et que le testeur lise quand même où il en est.
 */
#[AsCommand(
    name: 'betclash:playtest:attend',
    description: 'Attend qu\'un organisateur ouvre le lobby de la partie qu\'il crée, et imprime ses URL',
)]
final class PlaytestAwaitCommand extends Command
{
    /**
     * Le contrat de `--format=shell`, dans l'ordre d'impression. Il vit ici et
     * nulle part ailleurs : `bin/playtest-organisateur` lit ces clés, et son
     * test s'en sert pour fabriquer sa doublure de console.
     *
     * @var list<string>
     */
    public const array SHELL_KEYS = ['CODE', 'JOIN_URL', 'MASTER_URL', 'ORGANIZER_URL'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EventRepository $events,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%env(BETCLASH_MASTER_TOKEN)%')]
        private readonly string $masterToken,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'humain ou shell', 'humain')
            ->addOption('depuis', null, InputOption::VALUE_REQUIRED, 'Ne regarder que les parties créées après cet instant (horodatage Unix) : maintenant, par défaut')
            ->addOption('attente', null, InputOption::VALUE_REQUIRED, "Le délai d'attente, en secondes", '1800')
            ->addOption('intervalle', null, InputOption::VALUE_REQUIRED, 'Le temps entre deux lectures, en secondes', '2')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $progress = $io->getErrorStyle();

        // L'URL du mur porte son jeton : comme `betclash:playtest`, la commande
        // ne l'imprime pas dans la console du week-end.
        if ('prod' === $this->environment) {
            $progress->error('Cette commande sert aux parties de test : elle ne tourne pas en production.');

            return Command::FAILURE;
        }

        $since = $input->getOption('depuis');
        $event = $this->await(
            $progress,
            (new \DateTimeImmutable())->setTimestamp(null === $since ? \time() : self::number($since)),
            self::number($input->getOption('attente')),
            self::number($input->getOption('intervalle')),
        );

        if (!$event instanceof Event) {
            return Command::FAILURE;
        }

        $values = $this->values($event);

        if ('shell' === $input->getOption('format')) {
            foreach (self::SHELL_KEYS as $key) {
                $output->writeln($key.'='.$values[$key]);
            }

            return Command::SUCCESS;
        }

        $io->success(\sprintf('Le lobby de « %s » est ouvert — code %s.', $event->getName(), $values['CODE']));
        $io->definitionList(
            ['Joueurs' => $values['JOIN_URL']],
            ['Écran maître' => $values['MASTER_URL']],
            ['Organisateur' => $values['ORGANIZER_URL']],
        );

        return Command::SUCCESS;
    }

    /**
     * Sans le `clear()`, Doctrine rendrait les mêmes objets d'une lecture à
     * l'autre, et le brouillon ne quitterait jamais son étape.
     */
    private function await(SymfonyStyle $progress, \DateTimeImmutable $since, int $timeout, int $interval): ?Event
    {
        $deadline = \microtime(true) + $timeout;
        $seen = null;

        while (true) {
            $this->entityManager->clear();
            $drafts = [];

            foreach ($this->events->ownedSince($since) as $event) {
                if (EventStatus::Draft === $event->getStatus()) {
                    $drafts[] = $event;
                } elseif (EventStatus::Archived !== $event->getStatus()) {
                    return $event;
                }
            }

            // Une ligne par changement, pas une par lecture : une demi-heure
            // d'attente ne doit pas noyer la console.
            $state = $this->state($drafts);

            if ($state !== $seen) {
                $progress->writeln(\sprintf(' %s…', $state));
                $seen = $state;
            }

            if (\microtime(true) >= $deadline) {
                $progress->error(\sprintf('%s : aucun lobby ne s\'est ouvert dans le délai.', $state));

                return null;
            }

            \sleep($interval);
        }
    }

    /**
     * Où en est le testeur : rien encore, ou l'étape du dernier brouillon né.
     *
     * @param list<Event> $drafts
     */
    private function state(array $drafts): string
    {
        if ([] === $drafts) {
            return 'Aucune partie créée pour l\'instant';
        }

        $draft = $drafts[\count($drafts) - 1];
        $step = SetupStep::reachedIn($draft->getSetupStep());

        return \sprintf('« %s » en préparation, étape %d sur %d (%s)', $draft->getName(), $step->value, \count(SetupStep::cases()), $step->label());
    }

    /**
     * Toutes les URL passent par le générateur : le jeton du mur est un
     * paramètre de route, donc encodé.
     *
     * @return array<string, string>
     */
    private function values(Event $event): array
    {
        $code = $event->getJoinCode()->value;

        return [
            'CODE' => $code,
            'JOIN_URL' => $this->url('join', ['code' => $code]),
            'MASTER_URL' => $this->url('master', ['code' => $code, 't' => $this->masterToken]),
            'ORGANIZER_URL' => $this->url('organizer_event', ['code' => $code]),
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters): string
    {
        return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private static function number(mixed $value): int
    {
        return \is_numeric($value) ? \max(0, (int) $value) : 0;
    }
}
