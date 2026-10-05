<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\BetRepository;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\Exception\InvalidDuel;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\CancelDuel;
use App\Module\Duels\Service\CancelSettledDuel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Annuler un duel depuis la console, **à n'importe quel stade** (MVP-26, #27).
 *
 * Le desk sait déjà arrêter un duel annoncé ou en cours (MVP-19). Ce qu'il ne
 * sait pas faire, et ce pour quoi cette commande existe, c'est annuler un duel
 * **réglé** : le match arrangé qu'on découvre au dépouillement, dont les
 * jetons sont versés et les points comptés. `Duel::cancel()` et `VoidMarket`
 * renvoient tous deux ici, nommément.
 *
 * Le chemin est celui de doc/06-paris-et-cotes.md §7 : reprendre les gains des
 * parieurs, rendre les mises, reprendre le gain de terrain du vainqueur, et
 * sortir le duel du classement.
 *
 * **Relançable.** L'état du duel et l'argent ne tiennent pas dans la même
 * transaction ; si la seconde moitié casse, on relance la même commande, qui
 * rejoue les conséquences sans rien doubler — clés d'idempotence d'un côté,
 * machines à états de l'autre.
 *
 * L'identifiant du duel est celui que porte l'URL du desk : le commissaire l'a
 * sous les yeux au moment où il décide.
 */
#[AsCommand(
    name: 'betclash:duel:cancel',
    description: 'Annule un duel, règlement compris : reprend les gains, rend les mises',
)]
final class DuelCancelCommand extends Command
{
    use FindsTheEvent;

    public function __construct(
        private readonly DuelRepository $duels,
        private readonly CancelDuel $cancelDuel,
        private readonly CancelSettledDuel $cancelSettledDuel,
        private readonly Wallet $wallet,
        private readonly MarketRepository $markets,
        private readonly BetRepository $bets,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie')
            ->addArgument('duel', InputArgument::REQUIRED, 'L\'identifiant du duel, celui de l\'URL de l\'espace commissaire')
            ->addOption('motif', null, InputOption::VALUE_REQUIRED, 'Pourquoi — obligatoire, et public')
            ->addOption('rejouer', null, InputOption::VALUE_NONE, 'Annoncer à la salle qu\'il sera rejoué')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $event = $this->event($input, $io);

        if (null === $event) {
            return Command::FAILURE;
        }

        $duel = $this->duel($event, self::text($input->getArgument('duel')), $io);

        if (!$duel instanceof Duel) {
            return Command::FAILURE;
        }

        $reason = $this->reason($input, $io, 'Une annulation');

        if (null === $reason) {
            return Command::FAILURE;
        }

        $replay = true === $input->getOption('rejouer');
        $settled = DuelStatus::Settled === $duel->getStatus();

        try {
            if ($settled || DuelStatus::Cancelled === $duel->getStatus()) {
                ($this->cancelSettledDuel)($duel, $reason, $replay);
            } else {
                ($this->cancelDuel)($duel, $reason, $replay);
            }
        } catch (InvalidDuel $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Duel %s annulé — %s', $duel->getId()->toRfc4122(), $duel->getCancelReason()));

        if ($settled) {
            $io->writeln('Gains repris, mises rendues, classement recalculé.');
        }

        // Ce que l'annulation a coûté, joueur par joueur : le commissaire doit
        // pouvoir répondre tout de suite à celui qui lui montre son téléphone.
        // Les parieurs d'abord — ce sont eux dont l'argent a bougé sans qu'ils
        // aient rien fait.
        foreach ($this->touched($duel) as $player) {
            $io->writeln(\sprintf('Cagnotte de %s : %d jetons.', $player->getNickname(), $this->wallet->balance($player)));
        }

        if ($duel->isReplayed()) {
            $io->writeln('Annoncé comme « à rejouer » : aucun duel n\'a été recréé pour autant.');
        }

        return Command::SUCCESS;
    }

    /**
     * Ceux dont la cagnotte a pu bouger : les deux duellistes, et tous ceux qui
     * avaient misé sur ce duel. Chacun une fois, dans l'ordre d'arrivée.
     *
     * @return list<Participant>
     */
    private function touched(Duel $duel): array
    {
        $players = [];

        foreach ([$duel->getParticipantA(), $duel->getParticipantB()] as $player) {
            if ($player instanceof Participant) {
                $players[$player->getId()->toRfc4122()] = $player;
            }
        }

        $market = $this->markets->findOneBySubject(SubjectType::Duel, $duel->getId(), MarketKind::Winner);

        if (null !== $market) {
            foreach ($this->bets->findBy(['market' => $market], ['id' => 'ASC']) as $bet) {
                $players[$bet->getParticipant()->getId()->toRfc4122()] = $bet->getParticipant();
            }
        }

        return \array_values($players);
    }

    private function duel(Event $event, string $raw, SymfonyStyle $io): ?Duel
    {
        $duel = Uuid::isValid($raw) ? $this->duels->find(Uuid::fromString($raw)) : null;

        if (!$duel instanceof Duel || !$duel->getEvent()->getId()->equals($event->getId())) {
            $io->error(\sprintf('Aucun duel « %s » dans cette partie.', $raw));

            return null;
        }

        return $duel;
    }
}
