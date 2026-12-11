<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Admin\Repository\PenaltyRepository;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Event\DuelAnnounced;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La pénalité du commissaire, par la console (MVP-26, #27).
 *
 * Elle retire des points — la sanction de référence du match arrangé, −3
 * (doc/12-glossaire.md) — et, rarement, des jetons. Le motif et la signature
 * sont obligatoires : `doc/02-base-de-donnees.md` §6 ne laisse pas une
 * écriture d'Admin sans `memo` ni `created_by`.
 *
 * On observe les points au classement et les jetons à la cagnotte : c'est ce
 * que la salle voit, pas ce que la table contient.
 */
final class PenaltyCommandTest extends KernelTestCase
{
    use StartsTheGame;

    private KernelInterface $testKernel;

    private Event $event;

    private Participant $alice;

    private Participant $bob;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->alice = $this->player('Alice');
        $this->bob = $this->player('Bob');
        $this->player('Arbitre');

        self::startTheGame($this->event);
    }

    #[TestDox('La pénalité retire ses points au classement, sans toucher aux jetons')]
    public function testThePenaltyTakesItsPointsFromTheRanking(): void
    {
        $this->settleADuelWonBy($this->alice);
        $tokens = $this->balance($this->alice);

        $tester = $this->penalise(['pseudo' => 'Alice', '--motif' => 'Match arrangé.', '--par' => 'Arbitre']);

        $tester->assertCommandIsSuccessful();
        // Alice gagne 3–0, soit 4 points au barème ; la sanction de référence
        // lui en reprend 3.
        self::assertSame(1, $this->ranked('Alice')->points);
        self::assertSame(-3, $this->ranked('Alice')->penalty);
        self::assertSame($tokens, $this->balance($this->alice));
    }

    #[TestDox('Deux pénalités successives comptent deux fois')]
    public function testTwoSuccessivePenaltiesCountTwice(): void
    {
        $this->settleADuelWonBy($this->alice);

        $this->penalise(['pseudo' => 'Alice', '--motif' => 'Premier avertissement.', '--par' => 'Arbitre']);
        $this->penalise(['pseudo' => 'Alice', '--motif' => 'Second avertissement.', '--par' => 'Arbitre']);

        self::assertSame(-6, $this->ranked('Alice')->penalty);
        self::assertSame(-2, $this->ranked('Alice')->points);
    }

    #[TestDox('Les jetons partent du solde quand le commissaire les retire aussi')]
    public function testTokensLeaveTheWalletWhenTheCommissionerTakesThemToo(): void
    {
        $before = $this->balance($this->bob);

        $tester = $this->penalise([
            'pseudo' => 'Bob',
            '--jetons' => '25',
            '--motif' => 'Mise soufflée à un autre joueur.',
            '--par' => 'Arbitre',
        ]);

        $tester->assertCommandIsSuccessful();
        self::assertSame($before - 25, $this->balance($this->bob));
        self::assertStringContainsString((string) ($before - 25), $tester->getDisplay());
    }

    #[TestDox('La sanction retient le duel qui l\'a provoquée')]
    public function testThePenaltyRemembersTheDuelThatCausedIt(): void
    {
        $this->settleADuelWonBy($this->alice);
        $duel = self::getContainer()->get(DuelRepository::class)->findOneBy(['event' => $this->event]);
        self::assertInstanceOf(Duel::class, $duel);

        $this->penalise([
            'pseudo' => 'Alice',
            '--motif' => 'Match arrangé.',
            '--par' => 'Arbitre',
            '--duel' => $duel->getId()->toRfc4122(),
        ]);

        $penalties = self::getContainer()->get(PenaltyRepository::class)->ofEvent($this->event);

        self::assertCount(1, $penalties);
        self::assertTrue($penalties[0]->getRelatedDuelId()?->equals($duel->getId()));
    }

    #[TestDox('Un identifiant de duel qui n\'en est pas un est refusé')]
    public function testAnIdentifierThatIsNoDuelIsRefused(): void
    {
        $tester = $this->penalise([
            'pseudo' => 'Alice',
            '--motif' => 'Match arrangé.',
            '--par' => 'Arbitre',
            '--duel' => 'pas-un-uuid',
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(0, self::getContainer()->get(PenaltyRepository::class)->ofEvent($this->event));
    }

    #[TestDox('Une pénalité sans motif est refusée')]
    public function testAPenaltyWithoutAReasonIsRefused(): void
    {
        $tester = $this->penalise(['pseudo' => 'Alice', '--motif' => '  ', '--par' => 'Arbitre']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('motif', $tester->getDisplay());
    }

    #[TestDox('Une pénalité que personne ne signe est refusée')]
    public function testAPenaltyNobodySignsIsRefused(): void
    {
        $tester = $this->penalise(['pseudo' => 'Alice', '--motif' => 'Match arrangé.', '--par' => 'Fantôme']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Fantôme', $tester->getDisplay());
    }

    #[TestDox('Un pseudo inconnu est refusé')]
    public function testAnUnknownNicknameIsRefused(): void
    {
        $tester = $this->penalise(['pseudo' => 'Personne', '--motif' => 'Match arrangé.', '--par' => 'Arbitre']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Personne', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $arguments
     */
    private function penalise(array $arguments): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:penalty'));
        $tester->execute($arguments + ['code' => $this->event->getJoinCode()->value]);

        return $tester;
    }

    private function ranked(string $nickname): RankedPlayer
    {
        foreach (self::getContainer()->get(RankingReaderInterface::class)->individual($this->event) as $row) {
            if ($row->nickname === $nickname) {
                return $row;
            }
        }

        self::fail(\sprintf('« %s » n\'est pas au classement.', $nickname));
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    private function settleADuelWonBy(Participant $winner): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $phase = $this->event->getPhases()[0];
        self::assertNotNull($phase);

        $game = self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event)[0];

        $round = Round::published($this->event, $phase, 1, $game->id);
        $entityManager->persist($round);

        $duel = Duel::announce($round, $this->alice, $this->bob, $game->id, 1, 3);
        $entityManager->persist($duel);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DuelAnnounced(
            $duel->getId(),
            $this->event->getId(),
            $this->alice->getId(),
            'Alice',
            $this->bob->getId(),
            'Bob',
            jokerId: null,
            opensBets: true,
        ));

        $recordLeg = self::getContainer()->get(RecordLeg::class);
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
        $recordLeg($duel, $winner, $winner);
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), ParticipantRole::Player),
        );

        return $participant;
    }
}
