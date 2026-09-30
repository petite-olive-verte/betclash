<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\Exception\InvalidEmailAddress;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rattache une partie à un compte d'organisateur (#170).
 *
 * C'est le pont entre l'édition montée par `betclash:seed` et le web :
 * l'organisateur retrouve l'Olympiade dans « Mes évènements » sans la
 * recréer. Le compte naît s'il n'existe pas encore ; il se connectera ensuite
 * par lien magique, comme n'importe quel compte.
 */
#[AsCommand(
    name: 'betclash:event:owner',
    description: 'Rattache une partie à un compte d\'organisateur, créé au besoin',
)]
final class EventOwnerCommand extends Command
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Le slug de la partie, par exemple olympiade-2026')
            ->addArgument('email', InputArgument::REQUIRED, 'L\'adresse de l\'organisateur');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $slug = self::text($input->getArgument('slug'));
        $event = $this->events->findOneBySlug($slug);

        if (null === $event) {
            $io->error(\sprintf('Aucune partie « %s ».', $slug));

            return Command::FAILURE;
        }

        try {
            $email = EmailAddress::fromString(self::text($input->getArgument('email')));
        } catch (InvalidEmailAddress $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $owner = $this->users->findOneByEmail($email);

        if (null === $owner) {
            $owner = new User($email);
            $this->entityManager->persist($owner);
        }

        $event->giveTo($owner);
        $this->entityManager->flush();

        $io->success(\sprintf('« %s » appartient désormais à %s. Il la retrouve dans « Mes évènements ».', $event->getName(), $email));

        return Command::SUCCESS;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
