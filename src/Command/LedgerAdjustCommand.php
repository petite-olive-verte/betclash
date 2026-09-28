<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Betting\Domain\Exception\InvalidLedgerEntry;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Domain\ReferenceType;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Service\Ledger;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Entity\Participant;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Corriger une cagnotte à la main (MVP-26, #27).
 *
 * Le livre de comptes est append-only : corriger, c'est **ajouter** une ligne
 * de plus, jamais en réécrire une (doc/01-architecture.md §1). La commande ne
 * sait donc rien faire d'autre, et c'est volontaire — un `UPDATE` sur ce
 * livre est refusé par un trigger, pas seulement par une convention.
 *
 * Motif et signataire sont obligatoires : `doc/02-base-de-donnees.md` §6 dit
 * de l'ajustement manuel qu'il vient « toujours avec `memo` et `created_by` ».
 *
 * La clé d'idempotence nomme l'écriture elle-même. Deux ajustements de suite
 * sont deux décisions du commissaire, et rien ne doit en avaler une ; la
 * commande affiche la clé pour qu'à 23 h on sache ce qui vient de passer.
 */
#[AsCommand(
    name: 'betclash:ledger:adjust',
    description: 'Ajoute une ligne signée et motivée au livre de comptes',
)]
final class LedgerAdjustCommand extends Command
{
    use FindsTheEvent;

    public function __construct(
        private readonly Ledger $ledger,
        private readonly Wallet $wallet,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie')
            ->addArgument('pseudo', InputArgument::REQUIRED, 'Le pseudo du participant')
            ->addArgument('montant', InputArgument::REQUIRED, 'Les jetons ajoutés, négatifs pour en retirer')
            ->addOption('motif', null, InputOption::VALUE_REQUIRED, 'Pourquoi — obligatoire')
            ->addOption('par', null, InputOption::VALUE_REQUIRED, 'Le pseudo de qui corrige')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $event = $this->event($input, $io);

        if (null === $event) {
            return Command::FAILURE;
        }

        $participant = $this->participant($event, self::text($input->getArgument('pseudo')), $io);
        $signatory = $this->participant($event, self::text($input->getOption('par')), $io);

        if (!$participant instanceof Participant || !$signatory instanceof Participant) {
            return Command::FAILURE;
        }

        $reason = $this->reason($input, $io, 'Un ajustement');

        if (null === $reason) {
            return Command::FAILURE;
        }

        $amount = (int) self::text($input->getArgument('montant'));
        $entryId = Uuid::v7();

        try {
            $entry = $this->ledger->append(new LedgerEntry(
                $event,
                $participant,
                $amount,
                LedgerKind::ManualAdjustment,
                IdempotencyKey::manualAdjustment($entryId),
                \mb_substr(\sprintf('%+d · %s', $amount, $reason), 0, 120),
                ReferenceType::Manual,
                null,
                $signatory->getId(),
            ));
        } catch (InvalidLedgerEntry $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('%s : %+d jetons — %s', $participant->getNickname(), $entry->getAmount(), $reason));
        $io->writeln(\sprintf('Écriture %s, signée %s.', $entry->getIdempotencyKey()->value, $signatory->getNickname()));
        $io->writeln(\sprintf('Cagnotte de %s : %d jetons.', $participant->getNickname(), $this->wallet->balance($participant)));

        return Command::SUCCESS;
    }
}
