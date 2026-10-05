<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\JoinEvent;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Duels\Service\UnplayedGames;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Faire avancer la partie de test une fois les joueurs entrés (MVP-27b, #118).
 *
 * La commande attend l'effectif, puis lance la partie et publie le tour 1 —
 * par les services, pour que le mur et les téléphones suivent.
 */
final class PlaytestAdvanceCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    private string $code;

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;
    }

    #[TestDox("L'effectif atteint, la commande lance la partie")]
    public function testWithEnoughPlayersTheCommandStartsTheEvent(): void
    {
        $this->player('Chloé');
        $this->player('Malo');

        $tester = $this->runCommand(['--stade' => 'lancee', '--joueurs' => '2']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(EventStatus::Running, $this->event()->getStatus());
    }

    #[TestDox("L'effectif manquant, la commande échoue au terme de l'attente et dit le compte")]
    public function testWithoutEnoughPlayersTheCommandFailsAndSaysTheHeadcount(): void
    {
        $this->player('Chloé');

        $tester = $this->runCommand(['--stade' => 'lancee', '--joueurs' => '3']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('1/3 joueurs', $tester->getDisplay());
        self::assertSame(EventStatus::Open, $this->event()->getStatus());
    }

    #[TestDox("Un spectateur ne compte pas, et l'échec le rappelle")]
    public function testASpectatorDoesNotCountAndTheFailureSaysSo(): void
    {
        $this->player('Chloé');
        $this->spectator('Malo');

        $tester = $this->runCommand(['--stade' => 'lancee', '--joueurs' => '2']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('1/2 joueurs, 1 spectateur', $tester->getDisplay());
        self::assertStringContainsString('appariement', $tester->getDisplay());
    }

    #[TestDox('Un code de partie inconnu arrête la commande')]
    public function testAnUnknownJoinCodeStopsTheCommand(): void
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest:avance'));
        $tester->execute(['code' => 'ABCDEF', '--attente' => '0', '--intervalle' => '0']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    #[TestDox("Un stade qui n'existe pas arrête la commande")]
    public function testAnUnknownStageStopsTheCommand(): void
    {
        $tester = $this->runCommand(['--stade' => 'finale']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('lancee ou tour1', $tester->getDisplay());
    }

    #[TestDox('Le stade tour1 lance la partie et publie le premier tour, duels annoncés')]
    public function testTheTour1StageStartsTheEventAndPublishesTheFirstRound(): void
    {
        $this->player('Chloé');
        $this->player('Malo');

        $tester = $this->runCommand(['--stade' => 'tour1', '--joueurs' => '2']);

        $tester->assertCommandIsSuccessful();

        $event = $this->event();
        self::assertSame(EventStatus::Running, $event->getStatus());

        $rounds = self::getContainer()->get(RoundRepository::class)->of($event);
        self::assertCount(1, $rounds);
        self::assertSame(1, $rounds[0]->getNumber());

        $duels = self::getContainer()->get(DuelRepository::class)->inPlayingOrder($event);
        self::assertCount(1, $duels);
        self::assertSame(DuelStatus::Announced, $duels[0]->getStatus());
    }

    #[TestDox('Rejouée, la commande ne relance pas la partie et ne publie pas un second tour')]
    public function testReplayedTheCommandNeitherRestartsNorPublishesASecondRound(): void
    {
        $this->player('Chloé');
        $this->player('Malo');
        $this->runCommand(['--stade' => 'tour1', '--joueurs' => '2']);

        $tester = $this->runCommand(['--stade' => 'tour1', '--joueurs' => '2']);

        $tester->assertCommandIsSuccessful();
        self::assertCount(1, self::getContainer()->get(RoundRepository::class)->of($this->event()));
    }

    #[TestDox('Le jeu du tour 1 est le premier jeu non joué du catalogue')]
    public function testTheFirstRoundIsPlayedOnTheFirstUnplayedGameOfTheCatalogue(): void
    {
        $this->player('Chloé');
        $this->player('Malo');
        $first = self::getContainer()->get(UnplayedGames::class)->of($this->event())[0];

        $this->runCommand(['--stade' => 'tour1', '--joueurs' => '2']);

        $rounds = self::getContainer()->get(RoundRepository::class)->of($this->event());
        self::assertTrue($first->id->equals($rounds[0]->getGameId()));
    }

    #[TestDox("Un joueur entré pendant l'attente est vu, et le tour se publie sur cette lecture")]
    public function testAPlayerWhoArrivesDuringTheWaitIsSeenAndTheRoundIsPublished(): void
    {
        $this->player('Chloé');

        // Malo entre au deuxième tour de boucle, une fois l'EntityManager vidé :
        // c'est le seul moment où l'on peut voir la commande relire la base, puis
        // écrire avec ce qu'elle vient de lire. Un évènement resté détaché du
        // `clear()` rendrait `ChangePhase::start()` muet.
        $this->joinOnSecondClear('Malo');

        $tester = $this->runCommand(['--stade' => 'tour1', '--joueurs' => '2'], ['--attente' => '5']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1/2 joueurs…', $tester->getDisplay());

        $event = $this->event();
        self::assertSame(EventStatus::Running, $event->getStatus());
        self::assertCount(1, self::getContainer()->get(RoundRepository::class)->of($event));
        self::assertCount(1, self::getContainer()->get(DuelRepository::class)->inPlayingOrder($event));
    }

    #[TestDox("L'attente relit la base jusqu'au délai, sans répéter la même ligne")]
    public function testTheWaitRereadsTheDatabaseUntilTheDeadline(): void
    {
        $this->player('Chloé');

        $started = \microtime(true);
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest:avance'));
        $tester->execute(['code' => $this->code, '--joueurs' => '2', '--attente' => '1', '--intervalle' => '1']);
        $elapsed = \microtime(true) - $started;

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertGreaterThanOrEqual(1.0, $elapsed);

        // Une ligne par changement, pas une par lecture : dix minutes d'attente
        // ne doivent pas noyer la console.
        self::assertSame(1, \substr_count($tester->getDisplay(), '1/2 joueurs…'));
    }

    private function spectator(string $nickname): void
    {
        self::getContainer()->get(JoinEvent::class)(
            $this->event(),
            Nickname::fromString($nickname),
            $this->freeAvatar(),
            ParticipantRole::Spectator,
        );
    }

    /** Chacun son avatar : l'arbitre de la partie de test porte déjà le sien. */
    private function freeAvatar(): string
    {
        return Avatar::firstFree(self::getContainer()->get(ParticipantRepository::class)->wornAvatars($this->event()));
    }

    private function player(string $nickname): void
    {
        self::getContainer()->get(JoinEvent::class)(
            $this->event(),
            Nickname::fromString($nickname),
            $this->freeAvatar(),
            ParticipantRole::Player,
        );
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventFinder::class)->joinable($this->code);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    /**
     * Faire entrer un joueur au deuxième vidage de l'EntityManager, donc au
     * deuxième tour de la boucle d'attente. C'est la seule façon, dans un seul
     * processus, d'observer une arrivée en cours d'attente.
     */
    private function joinOnSecondClear(string $nickname): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $events = self::getContainer()->get(EventFinder::class);
        $code = $this->code;

        $entityManager->getEventManager()->addEventListener(Events::onClear, new class($entityManager, $events, $code, $nickname) {
            private int $cleared = 0;

            public function __construct(
                private readonly EntityManagerInterface $entityManager,
                private readonly EventFinder $events,
                private readonly string $code,
                private readonly string $nickname,
            ) {
            }

            public function onClear(): void
            {
                ++$this->cleared;

                if (2 !== $this->cleared) {
                    return;
                }

                $event = $this->events->joinable($this->code);

                if (!$event instanceof Event) {
                    return;
                }

                $this->entityManager->persist(new Participant(
                    $event,
                    Nickname::fromString($this->nickname),
                    'renard',
                    ParticipantRole::Player,
                ));
                $this->entityManager->flush();
            }
        });
    }

    /**
     * @param array<string, string> $options
     * @param array<string, string> $timing
     */
    private function runCommand(array $options = [], array $timing = []): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest:avance'));
        $tester->execute($options + $timing + ['code' => $this->code, '--attente' => '0', '--intervalle' => '0']);

        return $tester;
    }
}
