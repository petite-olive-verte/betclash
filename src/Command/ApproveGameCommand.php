<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\ApproveGame;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Inscrire un jeu au catalogue au nom de celui qui l'a proposé (MVP-23, #24).
 *
 * Le parrain est un **argument**, pas une option : la commande n'existe que
 * pour lui. Le catalogue sans parrain, celui de l'organisateur, est posé par
 * les fixtures (`betclash:seed`) et n'a rien à faire ici.
 *
 * C'est le seul chemin qui crée un **parrain** : le catalogue de départ vient
 * de l'organisateur, sans proposeur, et rien dans le MVP ne permet à un
 * participant de proposer un jeu depuis son téléphone (doc/13-tickets.md §1).
 * Sans parrain, ni les 10 jetons de la validation ni les 50 de l'élection
 * n'ont personne à créditer.
 *
 * Rejouable : un jeu déjà au catalogue n'est pas recréé, et la clé
 * d'idempotence de la prime empêche le second versement.
 */
#[AsCommand(
    name: 'betclash:game:approve',
    description: 'Inscrit un jeu au catalogue au nom de son parrain, et le crédite',
)]
final class ApproveGameCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly GameRepository $games,
        private readonly ApproveGame $approve,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie')
            ->addArgument('name', InputArgument::REQUIRED, 'Le nom du jeu')
            ->addArgument('parrain', InputArgument::REQUIRED, 'Le pseudo de celui qui l\'a proposé')
            ->addOption('materiel', null, InputOption::VALUE_REQUIRED, 'Le matériel à apporter', 'À apporter par le parrain.')
            ->addOption('regles', null, InputOption::VALUE_REQUIRED, 'Les règles, trois lignes au plus', 'Le parrain explique la règle sur place.')
            ->addOption('victoire', null, InputOption::VALUE_REQUIRED, 'La condition de victoire', 'Le meilleur score.')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'duel ou team', GameFormat::Duel->value)
            ->addOption('duree', null, InputOption::VALUE_REQUIRED, 'La durée d\'une manche, en minutes', '6')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $code = self::text($input->getArgument('code'));
        $event = $this->events->joinable($code);

        if (!$event instanceof Event) {
            $io->error(\sprintf('Aucune partie ouverte sous le code « %s ».', $code));

            return Command::FAILURE;
        }

        // Le catalogue est figé au lancement (#98). La console ne rouvre pas
        // la fenêtre des jeux d'équipe du dimanche (#148) : ce geste-là passe
        // par la section Les jeux du desk. La garde vit dans `ApproveGame`,
        // mais on la pré-vérifie ici, plus stricte : plus bas, le jeu est
        // `persist()` puis `flush()` **avant** l'appel au service, et laisser
        // l'exception remonter de là écrirait une ligne `proposed` que rien ne
        // rattrape — un jeu fantôme dont `uniq_game_game_name` retiendrait le
        // nom pour toujours.
        if (EventStatus::Open !== $event->getStatus()) {
            $io->error(GameRefused::catalogueClosed($event->getStatus())->getMessage());

            return Command::FAILURE;
        }

        $format = GameFormat::tryFrom(self::text($input->getOption('format')));

        if (!$format instanceof GameFormat) {
            $io->error(\sprintf('Le format « %s » n\'existe pas : duel ou team.', self::text($input->getOption('format'))));

            return Command::FAILURE;
        }

        $nickname = self::text($input->getArgument('parrain'));
        $sponsor = $this->participants->findOneBy([
            'event' => $event,
            'nicknameKey' => Nickname::fromString($nickname)->key,
        ]);

        if (!$sponsor instanceof Participant) {
            $io->error(\sprintf('« %s » n\'est pas dans la partie : le parrain doit l\'avoir rejointe.', $nickname));

            return Command::FAILURE;
        }

        $name = self::text($input->getArgument('name'));
        $game = $this->games->findOneBy(['event' => $event, 'name' => $name]);

        // Un jeu de ce nom est déjà là. On ne lui repose pas un parrain
        // par-dessus : `Game::approve()` recopie le proposeur dans le parrain
        // (doc/02-base-de-donnees.md §7), et rien ne défait ça. Rejouer la
        // commande à l'identique est sans effet — c'est ce qu'on veut d'une
        // commande de secours ; la rejouer au nom d'un autre est une erreur,
        // et se taire ferait croire au commissaire qu'un parrain a été posé.
        if ($game instanceof Game && !$game->isOwnedBy($sponsor)) {
            $io->error(\sprintf(
                '« %s » est déjà au catalogue%s. Le parrain d\'un jeu ne se réécrit pas : donne-lui un autre nom.',
                $game->getName(),
                null === $game->getSponsor() ? ', sans parrain' : ' — parrain '.$game->getSponsor()->getNickname(),
            ));

            return Command::FAILURE;
        }

        // Même raison que la garde du catalogue plus haut : `ApproveGame`
        // refuserait un second jeu au même parrain, mais après le `flush()`
        // du jeu proposé — un jeu fantôme de plus.
        $brought = $this->games->broughtBy($event, $sponsor, $game);

        if ($brought instanceof Game) {
            $io->error(GameRefused::sponsorAlreadyBrings($sponsor->getNickname(), $brought->getName())->getMessage());

            return Command::FAILURE;
        }

        if (!$game instanceof Game) {
            $game = new Game(
                $event,
                $name,
                self::text($input->getOption('materiel')),
                self::text($input->getOption('regles')),
                self::text($input->getOption('victoire')),
                $format,
                self::number($input->getOption('duree')),
                $sponsor,
            );
            $this->entityManager->persist($game);
            $this->entityManager->flush();
        }

        ($this->approve)($game);

        $io->success(\sprintf('« %s » est au catalogue — parrain %s.', $game->getName(), $nickname));

        return Command::SUCCESS;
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
