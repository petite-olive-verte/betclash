<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Admin\Domain\Exception\InvalidPenalty;
use App\Module\Admin\Service\ApplyPenalty;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Entity\Participant;
use App\Shared\Config\BetclashConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Sanctionner un participant depuis la console (MVP-26, #27).
 *
 * Il n'y a pas d'écran pour ça, et c'est délibéré : `doc/13-tickets.md` §1
 * renvoie la pénalité à une commande console « avec motif », parce qu'elle
 * arrive une fois par week-end et qu'on ne met pas une sanction à portée d'un
 * doigt sur une tablette posée sur un bar.
 *
 * Les points sont l'essentiel — sans `--points`, c'est la sanction de
 * référence de l'édition qui s'applique, `duels.fixed_match_penalty`. Les
 * jetons sont facultatifs et rares (doc/02-base-de-donnees.md §6).
 *
 * Motif et signature sont obligatoires : `doc/02-base-de-donnees.md` §6
 * n'accepte pas une écriture d'Admin au livre sans `memo` ni `created_by`, et
 * §9 pose `applied_by` sur la sanction elle-même.
 */
#[AsCommand(
    name: 'betclash:penalty',
    description: 'Retire des points, et parfois des jetons, à un participant — avec motif',
)]
final class PenaltyCommand extends Command
{
    use FindsTheEvent;

    public function __construct(
        private readonly ApplyPenalty $applyPenalty,
        private readonly Wallet $wallet,
        private readonly BetclashConfig $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Le code de la partie')
            ->addArgument('pseudo', InputArgument::REQUIRED, 'Le pseudo du sanctionné')
            ->addOption('motif', null, InputOption::VALUE_REQUIRED, 'Pourquoi — obligatoire, et public')
            ->addOption('par', null, InputOption::VALUE_REQUIRED, 'Le pseudo de qui sanctionne')
            ->addOption('points', null, InputOption::VALUE_REQUIRED, 'Les points retirés, en positif (défaut : la sanction de référence de l\'édition)')
            ->addOption('jetons', null, InputOption::VALUE_REQUIRED, 'Les jetons retirés, en positif', '0')
            ->addOption('duel', null, InputOption::VALUE_REQUIRED, 'Le duel qui l\'a provoquée, s\'il y en a un')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $event = $this->event($input, $io);

        if (null === $event) {
            return Command::FAILURE;
        }

        $reason = $this->reason($input, $io, 'Une pénalité');

        if (null === $reason) {
            return Command::FAILURE;
        }

        $sanctioned = $this->participant($event, self::text($input->getArgument('pseudo')), $io);
        $signatory = $this->participant($event, self::text($input->getOption('par')), $io);

        if (!$sanctioned instanceof Participant || !$signatory instanceof Participant) {
            return Command::FAILURE;
        }

        // Les montants se saisissent en positif — « retire 3 points » — et la
        // commande pose le signe. Taper `--points=-3` pour retirer trois
        // points marcherait aussi, mais `--points=3` pour en **donner** trois
        // serait un accident au troisième café.
        $points = -\abs($this->number($input->getOption('points'), -$this->config->duels->fixedMatchPenalty));
        $tokens = -\abs($this->number($input->getOption('jetons'), 0));

        $duel = self::text($input->getOption('duel'));

        if ('' !== $duel && !Uuid::isValid($duel)) {
            $io->error(\sprintf('« %s » n\'est pas un identifiant de duel.', $duel));

            return Command::FAILURE;
        }

        try {
            $penalty = ($this->applyPenalty)(
                $sanctioned,
                $points,
                $tokens,
                $reason,
                $signatory,
                '' === $duel ? null : Uuid::fromString($duel),
            );
        } catch (InvalidPenalty $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf(
            '%s : %d points, %d jetons — %s',
            $sanctioned->getNickname(),
            $penalty->getPoints(),
            $penalty->getTokens(),
            $penalty->getReason(),
        ));

        $io->writeln(\sprintf('Sanction %s, signée %s.', $penalty->getId()->toRfc4122(), $signatory->getNickname()));

        if (0 !== $penalty->getTokens()) {
            $io->writeln(\sprintf('Écriture %s au livre.', IdempotencyKey::penalty($penalty->getId())->value));
        }

        $io->writeln(\sprintf('Cagnotte de %s : %d jetons.', $sanctioned->getNickname(), $this->wallet->balance($sanctioned)));

        return Command::SUCCESS;
    }

    /** Un entier saisi en option, ou son défaut quand l'option est absente. */
    private function number(mixed $raw, int $default): int
    {
        $value = self::text($raw);

        return '' === $value ? $default : (int) $value;
    }
}
