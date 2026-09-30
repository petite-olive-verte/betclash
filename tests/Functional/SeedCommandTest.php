<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Le socle vu de bout en bout : `betclash:seed` doit poser une édition
 * complète, et pouvoir être rejoué sans rien abîmer.
 */
final class SeedCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    #[TestDox("La commande pose l'édition de référence")]
    public function testTheCommandInstallsTheReferenceEdition(): void
    {
        $tester = $this->runCommand('betclash:seed');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString("Olympiade de l'adresse", $tester->getDisplay());

        $config = self::getContainer()->get(BetclashConfig::class);

        $event = $this->events()->findOneBySlug($config->event->slug);
        self::assertInstanceOf(Event::class, $event);
        self::assertSame("Olympiade de l'adresse", $event->getName());
        self::assertSame('Édition 2', $event->getEdition());
        self::assertSame('Europe/Paris', $event->getTimezone());
        self::assertSame('2026-10-10 10:00:00', $event->getStartsAt()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i:s'));

        // Le lobby est ouvert : on peut rejoindre par le code dès le seed.
        self::assertSame(EventStatus::Open, $event->getStatus());

        $code = $event->getJoinCode()->value;
        self::assertSame(JoinCode::LENGTH, \strlen($code));
        self::assertSame(\strlen($code), \strspn($code, JoinCode::ALPHABET));
    }

    #[TestDox("La configuration de l'édition est un objet typé")]
    public function testTheEditionConfigIsATypedObject(): void
    {
        $config = self::getContainer()->get(BetclashConfig::class);

        self::assertSame('olympiade-2026', $config->event->slug);
        self::assertSame('2026-10-10T10:00:00+02:00', $config->event->startsAt->format(\DATE_ATOM));
        self::assertSame(4, $config->defaultRules->duels->pointsFor(3, 0));
        self::assertSame(4, $config->defaultRules->teams->size);
        self::assertSame(100, $config->defaultRules->betting->startingTokens);
        self::assertSame(0.20, $config->defaultRules->betting->maxStakeRatio);
        self::assertSame(0, $config->defaultRules->betting->rewards->bestGame);
        self::assertSame(['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'], $config->defaultRules->titles);
    }

    #[TestDox("Le programme suit les cinq phases de l'édition, un seul vote juste avant la remise des prix")]
    public function testTheScheduleFollowsTheFivePhasesOfTheEdition(): void
    {
        $this->runCommand('betclash:seed');

        $phases = $this->entityManager->getRepository(Phase::class)->findBy([], ['position' => 'ASC']);

        self::assertCount(5, $phases);
        self::assertSame(
            [PhaseKind::Duels, PhaseKind::Draft, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::Ceremony],
            \array_map(static fn (Phase $phase): PhaseKind => $phase->getKind(), $phases),
        );
        self::assertSame(['scope' => 'all_games'], $phases[3]->getSettings());
    }

    #[TestDox('Le catalogue compte huit jeux 1v1 et six jeux d\'équipe, tous retenus')]
    public function testTheCatalogueHoldsEightOneVersusOneGamesAndSixTeamGames(): void
    {
        $this->runCommand('betclash:seed');

        $games = $this->entityManager->getRepository(Game::class)->findAll();

        self::assertCount(OlympiadeFixtures::catalogueSize(), $games);
        // Un jeu n'a qu'un format (#149) : les six jeux qui se jouent aussi en
        // équipe ont leur jumeau « … en équipe ».
        self::assertCount(8, \array_filter($games, static fn (Game $game): bool => GameFormat::Duel === $game->getFormat()));
        self::assertCount(6, \array_filter($games, static fn (Game $game): bool => GameFormat::Team === $game->getFormat()));

        foreach ($games as $game) {
            self::assertSame(GameStatus::Approved, $game->getStatus());
            // Le catalogue de départ vient de l'organisateur : pas de parrain,
            // donc pas de jetons à créditer.
            self::assertNull($game->getSponsor());
        }
    }

    #[TestDox("La commande rejouée ne double pas l'édition")]
    public function testAReplayedCommandDoesNotDuplicateTheEdition(): void
    {
        $this->runCommand('betclash:seed');
        $first = $this->events()->findOneBySlug('olympiade-2026');
        self::assertInstanceOf(Event::class, $first);
        $code = $first->getJoinCode()->value;

        $this->entityManager->clear();
        $tester = $this->runCommand('betclash:seed');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('déjà en base', $tester->getDisplay());
        self::assertCount(1, $this->events()->findAll());
        self::assertCount(5, $this->entityManager->getRepository(Phase::class)->findAll());
        self::assertCount(OlympiadeFixtures::catalogueSize(), $this->entityManager->getRepository(Game::class)->findAll());

        $replayed = $this->events()->findOneBySlug('olympiade-2026');
        self::assertInstanceOf(Event::class, $replayed);
        self::assertSame($code, $replayed->getJoinCode()->value);
    }

    private function runCommand(string $command): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find($command));
        $tester->execute([]);

        return $tester;
    }

    private function events(): EventRepository
    {
        return self::getContainer()->get(EventRepository::class);
    }
}
