<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\LedgerEntryRepository;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Inscrire un jeu au catalogue au nom de son proposeur (MVP-23, #24).
 *
 * C'est le seul chemin qui crée un **parrain** : le catalogue de départ vient
 * de l'organisateur et n'en a pas (doc/02-base-de-donnees.md §7). Sans
 * parrain, ni les 10 jetons de la validation ni les 50 de l'élection n'ont
 * personne à créditer.
 */
final class ApproveGameCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    private Event $event;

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
        $this->player('Chloé');
    }

    #[TestDox('La commande inscrit le jeu au catalogue et crédite son parrain')]
    public function testTheCommandAddsTheGameToTheCatalogueAndCreditsItsSponsor(): void
    {
        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);

        $tester->assertCommandIsSuccessful();

        $game = $this->game('Ricochets de bouchon');
        self::assertSame(GameStatus::Approved, $game->getStatus());
        self::assertSame('Chloé', $game->getSponsor()?->getNickname());
        self::assertSame(10, $this->rewardOf('Chloé'));
    }

    #[TestDox('Rejouée, la commande ne paie pas une seconde fois')]
    public function testReplayedTheCommandDoesNotPayASecondTime(): void
    {
        $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);
        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(10, $this->rewardOf('Chloé'));
        self::assertCount(1, \array_filter(
            self::getContainer()->get(GameRepository::class)->findBy(['event' => $this->event]),
            static fn (Game $game): bool => 'Ricochets de bouchon' === $game->getName(),
        ));
    }

    #[TestDox('Un jeu déjà au catalogue ne change pas de parrain, et la commande le dit')]
    public function testAGameAlreadyInTheCatalogueDoesNotChangeSponsor(): void
    {
        $this->player('Malo');

        // « Mölkky » vient de l'organisateur : il n'a pas de parrain, et
        // rien ne doit laisser croire qu'on vient de lui en donner un.
        $tester = $this->approves(['name' => 'Mölkky', 'parrain' => 'Malo']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('déjà au catalogue', $tester->getDisplay());
        self::assertNull($this->game('Mölkky')->getSponsor());
        self::assertSame(0, $this->rewardOf('Malo'));
    }

    #[TestDox("Rejouée au nom d'un autre parrain, la commande refuse")]
    public function testReplayedForAnotherSponsorTheCommandRefuses(): void
    {
        $this->player('Malo');
        $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);

        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Malo']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('Chloé', $this->game('Ricochets de bouchon')->getSponsor()?->getNickname());
        self::assertSame(0, $this->rewardOf('Malo'));
    }

    #[TestDox('Un pseudo que la partie ne connaît pas arrête la commande')]
    public function testANicknameTheGameDoesNotKnowStopsTheCommand(): void
    {
        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Personne']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Personne', $tester->getDisplay());
        self::assertNull(self::getContainer()->get(GameRepository::class)
            ->findOneBy(['event' => $this->event, 'name' => 'Ricochets de bouchon']));
    }

    #[TestDox('Un code de partie inconnu arrête la commande')]
    public function testAnUnknownJoinCodeStopsTheCommand(): void
    {
        $tester = $this->runCommand(['code' => 'INCONNU', 'name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    #[TestDox('Le jeu inscrit est au vote du scrutin de son format')]
    public function testTheAddedGameIsUpForVoteInItsFormatsBallot(): void
    {
        $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé', '--format' => 'team']);

        $game = $this->game('Ricochets de bouchon');
        self::assertSame('team', $game->getFormat()->value);
        self::assertSame(GameStatus::Approved, $game->getStatus());
    }

    #[TestDox('Le format « Les deux » n\'existe plus, et la commande le refuse sans laisser de jeu en base')]
    public function testTheBothFormatNoLongerExistsAndTheCommandRefusesIt(): void
    {
        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé', '--format' => 'both']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('duel ou team', $tester->getDisplay());
        self::assertNull(self::getContainer()->get(GameRepository::class)->named($this->event, 'Ricochets de bouchon'));
    }

    #[TestDox('Une fois la partie lancée, la commande refuse sans laisser de jeu en base')]
    public function testOnceTheEventIsRunningTheCommandRefusesWithoutLeavingAGameBehind(): void
    {
        $this->player('Malo');
        self::getContainer()->get(ChangePhase::class)->start($this->event);

        $tester = $this->approves(['name' => 'Ricochets de bouchon', 'parrain' => 'Chloé']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('La partie est lancée', $tester->getDisplay());

        // Le refus vient **avant** toute écriture. La commande persiste et
        // flushe le jeu avant d'appeler le service : une garde qui n'aurait
        // vécu que dans le service aurait laissé ici une ligne `proposed`,
        // dans aucune liste du desk, dont le nom resterait pris à jamais par
        // `uniq_game_game_name` (#98).
        self::assertNull(self::getContainer()->get(GameRepository::class)
            ->findOneBy(['event' => $this->event, 'name' => 'Ricochets de bouchon']));
        self::assertSame(0, $this->rewardOf('Chloé'));
    }

    /**
     * @param array<string, string> $arguments
     */
    private function approves(array $arguments): CommandTester
    {
        return $this->runCommand($arguments + ['code' => $this->event->getJoinCode()->value]);
    }

    /**
     * @param array<string, string> $arguments
     */
    private function runCommand(array $arguments): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:game:approve'));
        $tester->execute($arguments);

        return $tester;
    }

    private function rewardOf(string $nickname): int
    {
        $paid = 0;

        /** @var list<LedgerEntry> $entries */
        $entries = self::getContainer()->get(LedgerEntryRepository::class)
            ->findBy(['kind' => LedgerKind::GameApproved]);

        foreach ($entries as $entry) {
            if ($entry->getParticipant()?->getNickname() === $nickname) {
                $paid += $entry->getAmount();
            }
        }

        return $paid;
    }

    private function game(string $name): Game
    {
        $game = self::getContainer()->get(GameRepository::class)
            ->findOneBy(['event' => $this->event, 'name' => $name]);
        self::assertInstanceOf(Game::class, $game);

        return $game;
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        return $participant;
    }
}
