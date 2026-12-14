<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\UserRepository;
use App\Module\Organizer\Domain\EventDetails;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Module\Organizer\Domain\SetupStep;
use App\Module\Organizer\Service\EventSetup;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Créer une partie depuis la console (#302).
 *
 * Le premier « Continuer » de l'assistant, sans navigateur : le brouillon
 * naît par `EventSetup::create`, avec le programme, les jeux et les titres de
 * son mode. Il appartient au compte de l'adresse, créé au besoin comme pour
 * `betclash:event:owner` ; l'organisateur le reprend dans « Mes évènements ».
 */
#[AsCommand(
    name: 'betclash:event:create',
    description: 'Crée le brouillon d\'une partie, comme l\'assistant, pour un compte d\'organisateur',
)]
final class EventCreateCommand extends Command
{
    public function __construct(
        private readonly EventSetup $setup,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly BetclashConfig $config,
        private readonly UrlGeneratorInterface $urls,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'L\'adresse de l\'organisateur')
            ->addArgument('name', InputArgument::REQUIRED, 'Le nom de la partie')
            ->addOption('debut', null, InputOption::VALUE_REQUIRED, 'Le début, heure locale, par exemple 2026-12-15T18:00')
            ->addOption('fin', null, InputOption::VALUE_REQUIRED, 'La fin, heure locale')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'olympiade ou christmas_lyve', EventMode::Olympiade->value)
            ->addOption('lieu', null, InputOption::VALUE_REQUIRED, 'Le lieu, facultatif', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $mode = EventMode::tryFrom(self::text($input->getOption('mode')));

        if (null === $mode) {
            $io->error(\sprintf('Mode « %s » inconnu : olympiade ou christmas_lyve.', self::text($input->getOption('mode'))));

            return Command::FAILURE;
        }

        // Tout se lit avant d'écrire : un refus ne laisse ni compte ni partie.
        try {
            $email = EmailAddress::fromString(self::text($input->getArgument('email')));
            $details = EventDetails::fromForm([
                'name' => self::text($input->getArgument('name')),
                'starts_at' => self::text($input->getOption('debut')),
                'ends_at' => self::text($input->getOption('fin')),
                'venue' => self::text($input->getOption('lieu')),
            ], $this->config->event->timezone);
        } catch (InvalidEmailAddress|InvalidSetup $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $owner = $this->users->findOneByEmail($email);

        if (null === $owner) {
            $owner = new User($email);
            $this->entityManager->persist($owner);
        }

        $event = $this->setup->create($owner, $details, $mode);
        $code = $event->getJoinCode()->value;

        $io->success([
            \sprintf('« %s » (%s), code %s, appartient à %s.', $event->getName(), $mode->label(), $code, $email),
            'Il la reprend dans « Mes évènements », ou ici : '.$this->urls->generate('organizer_setup', ['code' => $code, 'step' => SetupStep::Format->slug()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);

        return Command::SUCCESS;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
