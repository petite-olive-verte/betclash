<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\PlaytestCommand;
use App\DataFixtures\ChristmasFixtures;
use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\JoinEvent;
use App\Module\Core\Service\RecoveryLink;
use App\Module\Games\Entity\Game;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Monter une partie de test à côté de l'Olympiade (MVP-27b, #118).
 *
 * La commande ne sert qu'aux répétitions : elle pose un évènement jetable,
 * son Arbitre joueur, et imprime tout ce qu'il faut ouvrir.
 */
final class PlaytestCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    /** Le jeton du mur tel que l'environnement le pose, à remettre en place. */
    private string $masterToken;

    private Event $olympiade;

    protected function setUp(): void
    {
        $this->masterToken = self::token();
        $this->testKernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        // L'Olympiade est déjà en base, comme sur la machine du testeur : la
        // partie de test naît à côté, sans rien lui prendre.
        $this->olympiade = self::getContainer()->get(OlympiadeFixtures::class)->load();
    }

    /**
     * Les variables d'environnement vivent dans le processus, pas dans le
     * noyau : un jeton posé ici et laissé en place suivrait les cas suivants.
     */
    protected function tearDown(): void
    {
        $_ENV['BETCLASH_MASTER_TOKEN'] = $this->masterToken;

        parent::tearDown();
    }

    #[TestDox("La commande pose une partie de test ouverte, à côté de l'Olympiade")]
    public function testTheCommandCreatesAnOpenTestEventNextToTheOlympiade(): void
    {
        $tester = $this->runCommand();

        $tester->assertCommandIsSuccessful();

        $playtest = $this->playtest();
        self::assertStringStartsWith('playtest-', $playtest->getSlug());
        self::assertSame(EventStatus::Open, $playtest->getStatus());
        self::assertCount(4, $playtest->getPhases());
        self::assertCount(OlympiadeFixtures::catalogueSize(), $this->games($playtest));

        // L'Olympiade garde son code, son catalogue et ses participants.
        $olympiade = $this->events()->findOneBySlug($this->olympiade->getSlug());
        self::assertInstanceOf(Event::class, $olympiade);
        self::assertSame($this->olympiade->getJoinCode()->value, $olympiade->getJoinCode()->value);
        self::assertSame([], self::getContainer()->get(ParticipantRepository::class)->roster($olympiade));
        self::assertCount(OlympiadeFixtures::catalogueSize(), $this->games($olympiade));
    }

    #[TestDox('« Arbitre » entre en joueur : il compte dans l\'appariement')]
    public function testArbitreJoinsAsAPlayer(): void
    {
        $this->runCommand();

        $playtest = $this->playtest();
        $participants = self::getContainer()->get(ParticipantRepository::class)->roster($playtest);

        self::assertCount(1, $participants);
        self::assertSame('Arbitre', $participants[0]->getNickname());
        self::assertSame(ParticipantRole::Player, $participants[0]->getRole());
        self::assertCount(1, self::getContainer()->get(ParticipantRepository::class)->players($playtest));
    }

    #[TestDox('Deux lancements de suite donnent deux parties distinctes')]
    public function testTwoRunsCreateTwoDistinctEvents(): void
    {
        $this->runCommand();
        $this->runCommand();

        $playtests = $this->playtests();

        self::assertCount(2, $playtests);
        self::assertNotSame($playtests[0]->getSlug(), $playtests[1]->getSlug());
        self::assertNotSame($playtests[0]->getJoinCode()->value, $playtests[1]->getJoinCode()->value);
    }

    #[TestDox("Le slug est daté dans le fuseau de l'évènement, pas en UTC")]
    public function testTheSlugIsStampedInTheEventTimezone(): void
    {
        $this->runCommand();

        $timezone = new \DateTimeZone(self::getContainer()->get(BetclashConfig::class)->event->timezone);
        $stamp = \substr($this->playtest()->getSlug(), \strlen('playtest-'), 15);
        $stamped = \DateTimeImmutable::createFromFormat('Ymd-His', $stamp, $timezone);

        self::assertInstanceOf(\DateTimeImmutable::class, $stamped);
        // Le conteneur tourne en UTC : lu comme une heure de Paris, un
        // horodatage UTC serait à une ou deux heures d'ici.
        self::assertLessThan(120, \abs($stamped->getTimestamp() - (new \DateTimeImmutable())->getTimestamp()));
    }

    #[TestDox("En production, la commande refuse et n'écrit rien")]
    public function testInProductionTheCommandRefuses(): void
    {
        // Le seul moyen de jouer l'environnement de production sans monter un
        // noyau `prod` : la commande le reçoit par son constructeur.
        $tester = new CommandTester(new PlaytestCommand(
            fixtures: self::getContainer()->get(OlympiadeFixtures::class),
            christmas: self::getContainer()->get(ChristmasFixtures::class),
            join: self::getContainer()->get(JoinEvent::class),
            links: self::getContainer()->get(RecoveryLink::class),
            urls: self::getContainer()->get(UrlGeneratorInterface::class),
            config: self::getContainer()->get(BetclashConfig::class),
            masterToken: 'peu importe',
            environment: 'prod',
        ));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('production', $tester->getDisplay());
        self::assertSame([], $this->playtests());
    }

    #[TestDox('Le résumé donne le code et les URL, et ne donne jamais le mot de passe staff')]
    public function testTheSummaryGivesTheCodeAndTheUrlsButNeverTheStaffPassword(): void
    {
        $display = $this->runCommand()->getDisplay();
        $code = $this->playtest()->getJoinCode()->value;

        self::assertStringContainsString($code, $display);
        self::assertStringContainsString('/j/'.$code, $display);
        self::assertStringContainsString('/e/'.$code.'/master', $display);
        self::assertStringContainsString('/e/'.$code.'/staff', $display);
        self::assertStringContainsString('/e/'.$code.'/desk', $display);
        self::assertStringContainsString('/e/'.$code.'/desk/direction', $display);

        // Le mot de passe ouvre l'écriture et se tape à la main : la commande
        // dit où il vit, elle ne le recopie pas.
        self::assertStringContainsString('BETCLASH_STAFF_PASSWORD', $display);
        self::assertStringNotContainsString(self::password(), $display);
    }

    #[TestDox('La sortie machine rend une ligne CLE=valeur par information attendue')]
    public function testTheMachineOutputYieldsOneKeyValueLinePerExpectedPiece(): void
    {
        $tester = $this->runCommand(['--format' => 'shell']);

        $keys = [];

        foreach (\explode("\n", \trim($tester->getDisplay())) as $line) {
            self::assertMatchesRegularExpression('/^[A-Z_]+=\S/', $line);
            $keys[] = \substr($line, 0, (int) \strpos($line, '='));
        }

        self::assertSame(PlaytestCommand::SHELL_KEYS, $keys);
        self::assertSame($this->playtest()->getJoinCode()->value, $this->shell($tester)['CODE']);
    }

    #[TestDox("Le jeton du mur part encodé dans l'URL de l'écran maître")]
    public function testTheMasterTokenIsEncodedInTheMasterUrl(): void
    {
        // Un jeton hostile : concaténé à la main, il casserait la requête, et
        // `hash_equals` refuserait le vrai écran.
        $_ENV['BETCLASH_MASTER_TOKEN'] = 'jeton hostile & suite';

        $master = $this->shell($this->runCommand(['--format' => 'shell']))['MASTER_URL'];

        self::assertStringContainsString('t=jeton%20hostile%20%26%20suite', $master);
        self::assertStringNotContainsString('jeton hostile & suite', $master);
    }

    #[TestDox("L'URL d'Arbitre est un lien de reprise signé, à usage unique")]
    public function testTheArbitreUrlIsASignedRecoveryLink(): void
    {
        $refereeUrl = $this->shell($this->runCommand(['--format' => 'shell']))['ARBITRE_URL'];

        self::assertStringContainsString('/e/'.$this->playtest()->getJoinCode()->value.'/recovery', $refereeUrl);
        self::assertStringContainsString('nonce=', $refereeUrl);
        self::assertStringContainsString('_hash=', $refereeUrl);
    }

    /**
     * La sortie machine, relue comme le script la relit : la valeur est tout
     * ce qui suit le premier `=`.
     *
     * @return array<string, string>
     */
    private function shell(CommandTester $tester): array
    {
        $values = [];

        foreach (\explode("\n", \trim($tester->getDisplay())) as $line) {
            [$key, $value] = \explode('=', $line, 2);
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, string> $options
     */
    private function runCommand(array $options = []): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest'));
        $tester->execute($options);

        return $tester;
    }

    /** La partie de test : le seul évènement qui n'est pas l'Olympiade. */
    private function playtest(): Event
    {
        $playtests = $this->playtests();

        self::assertCount(1, $playtests);

        return $playtests[0];
    }

    /**
     * Tout ce qui n'est pas l'Olympiade, dans l'ordre de création.
     *
     * @return list<Event>
     */
    private function playtests(): array
    {
        return \array_values(\array_filter(
            $this->events()->findAll(),
            fn (Event $event): bool => $event->getSlug() !== $this->olympiade->getSlug(),
        ));
    }

    /** Le mot de passe du desk tel que l'environnement le pose. */
    private static function password(): string
    {
        $password = $_ENV['BETCLASH_STAFF_PASSWORD'] ?? '';

        self::assertIsString($password);
        self::assertNotSame('', $password);

        return $password;
    }

    private static function token(): string
    {
        $token = $_ENV['BETCLASH_MASTER_TOKEN'] ?? '';

        self::assertIsString($token);

        return $token;
    }

    /**
     * Le catalogue d'une partie.
     *
     * @return list<Game>
     */
    private function games(Event $event): array
    {
        /** @var list<Game> $games */
        $games = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Game::class)->findBy(['event' => $event]);

        return $games;
    }

    private function events(): EventRepository
    {
        return self::getContainer()->get(EventRepository::class);
    }
}
