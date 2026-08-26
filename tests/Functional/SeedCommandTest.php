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
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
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
    private KernelInterface $noyau;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->noyau = self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testLaCommandePoseLEditionDeReference(): void
    {
        $tester = $this->lance('betclash:seed');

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

    public function testLaConfigurationDeLEditionEstUnObjetType(): void
    {
        $config = self::getContainer()->get(BetclashConfig::class);

        self::assertSame('olympiade-2026', $config->event->slug);
        self::assertSame('2026-10-10T10:00:00+02:00', $config->event->startsAt->format(\DATE_ATOM));
        self::assertSame(5, $config->duels->rounds);
        self::assertSame(4, $config->duels->pointsFor(2, 0));
        self::assertSame(4, $config->teams->count);
        self::assertSame(100, $config->betting->startingTokens);
        self::assertSame(0.20, $config->betting->maxStakeRatio);
        self::assertSame(50, $config->betting->rewards->bestGame);
        self::assertSame(['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'], $config->titles);
    }

    public function testLeProgrammeSuitLesSixPhasesDeLEdition(): void
    {
        $this->lance('betclash:seed');

        $phases = $this->entityManager->getRepository(Phase::class)->findBy([], ['position' => 'ASC']);

        self::assertCount(6, $phases);
        self::assertSame(
            [PhaseKind::Duels, PhaseKind::Vote, PhaseKind::Draft, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::Ceremony],
            \array_map(static fn (Phase $phase): PhaseKind => $phase->getKind(), $phases),
        );
        self::assertSame(['scope' => 'duel_games'], $phases[1]->getSettings());
    }

    public function testLeCatalogueCompteHuitJeuxRetenus(): void
    {
        $this->lance('betclash:seed');

        $games = $this->entityManager->getRepository(Game::class)->findAll();

        self::assertCount(OlympiadeFixtures::catalogueSize(), $games);
        self::assertCount(8, $games);

        foreach ($games as $game) {
            self::assertSame(GameStatus::Approved, $game->getStatus());
            // Le catalogue de départ vient de l'organisateur : pas de parrain,
            // donc pas de jetons à créditer.
            self::assertNull($game->getSponsor());
            self::assertGreaterThanOrEqual(1, $game->getTables());
        }
    }

    public function testLaCommandeRejoueeNeDoublePasLEdition(): void
    {
        $this->lance('betclash:seed');
        $premier = $this->events()->findOneBySlug('olympiade-2026');
        self::assertInstanceOf(Event::class, $premier);
        $code = $premier->getJoinCode()->value;

        $this->entityManager->clear();
        $tester = $this->lance('betclash:seed');

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('déjà en base', $tester->getDisplay());
        self::assertCount(1, $this->events()->findAll());
        self::assertCount(6, $this->entityManager->getRepository(Phase::class)->findAll());
        self::assertCount(8, $this->entityManager->getRepository(Game::class)->findAll());

        $rejoue = $this->events()->findOneBySlug('olympiade-2026');
        self::assertInstanceOf(Event::class, $rejoue);
        self::assertSame($code, $rejoue->getJoinCode()->value);
    }

    private function lance(string $command): CommandTester
    {
        $tester = new CommandTester((new Application($this->noyau))->find($command));
        $tester->execute([]);

        return $tester;
    }

    private function events(): EventRepository
    {
        return self::getContainer()->get(EventRepository::class);
    }
}
