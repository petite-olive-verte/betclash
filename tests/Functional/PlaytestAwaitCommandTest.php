<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\PlaytestAwaitCommand;
use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Organizer\Domain\EventDetails;
use App\Module\Organizer\Service\EventSetup;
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
 * Attendre la partie qu'un organisateur crée à la main.
 *
 * La commande ne crée rien : elle guette une partie née après son lancement,
 * avec un organisateur, et rend ses URL quand le lobby ouvre.
 */
final class PlaytestAwaitCommandTest extends KernelTestCase
{
    private KernelInterface $testKernel;

    private User $camille;

    protected function setUp(): void
    {
        $this->testKernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->camille = new User(EmailAddress::fromString('camille@exemple.fr'));
        $entityManager->persist($this->camille);
        $entityManager->flush();
    }

    #[TestDox('Le lobby ouvert, la commande rend le code et les URL de la partie')]
    public function testOnceTheLobbyIsOpenTheCommandYieldsTheCodeAndTheUrls(): void
    {
        $code = $this->anOpenLobby()->getJoinCode()->value;

        $tester = $this->runCommand(['--format' => 'shell'], separately: true);

        $tester->assertCommandIsSuccessful();

        $values = [];

        foreach (\explode("\n", \trim($tester->getDisplay())) as $line) {
            [$key, $value] = \explode('=', $line, 2);
            $values[$key] = $value;
        }

        // Rien d'autre que le contrat sur la sortie standard : c'est elle que
        // le script capture.
        self::assertSame(PlaytestAwaitCommand::SHELL_KEYS, \array_keys($values));
        self::assertSame($code, $values['CODE']);
        self::assertStringEndsWith('/j/'.$code, $values['JOIN_URL']);
        self::assertStringContainsString('/e/'.$code.'/master?t=', $values['MASTER_URL']);
        self::assertStringEndsWith('/evenements/'.$code, $values['ORGANIZER_URL']);
    }

    #[TestDox("Un brouillon ne suffit pas : la commande échoue au terme de l'attente et dit son étape")]
    public function testADraftIsNotEnoughAndTheFailureSaysItsStep(): void
    {
        $this->aDraft();

        $tester = $this->runCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('« Tournoi de Noël » en préparation, étape 2 sur 6', $tester->getDisplay());
    }

    #[TestDox("La progression part sur la sortie d'erreur, pas dans ce que le script capture")]
    public function testTheProgressGoesToTheErrorOutput(): void
    {
        $this->aDraft();

        $tester = $this->runCommand(['--format' => 'shell'], separately: true);

        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('en préparation', $tester->getErrorOutput());
    }

    #[TestDox("Une partie ouverte avant le lancement de la commande n'est pas celle qu'on attend")]
    public function testAnEventOpenedBeforeTheCommandStartedIsNotTheOne(): void
    {
        $this->anOpenLobby();

        $tester = $this->runCommand(['--depuis' => (string) (\time() + 3600)]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Aucune partie créée', $tester->getDisplay());
    }

    #[TestDox("Une partie sans organisateur — seed, playtest — n'est pas celle qu'on attend")]
    public function testAnEventWithoutAnOrganizerIsNotTheOne(): void
    {
        self::getContainer()->get(OlympiadeFixtures::class)->load();

        $tester = $this->runCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Aucune partie créée', $tester->getDisplay());
    }

    #[TestDox('En production, la commande refuse')]
    public function testInProductionTheCommandRefuses(): void
    {
        $this->anOpenLobby();

        $tester = new CommandTester(new PlaytestAwaitCommand(
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            events: self::getContainer()->get(EventRepository::class),
            urls: self::getContainer()->get(UrlGeneratorInterface::class),
            masterToken: 'peu importe',
            environment: 'prod',
        ));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('production', $tester->getDisplay());
    }

    /**
     * Sans attente : la base est lue une fois. `--depuis` remonte d'une heure,
     * les parties du cas étant nées avant que la commande ne démarre.
     *
     * @param array<string, string> $options
     */
    private function runCommand(array $options = [], bool $separately = false): CommandTester
    {
        $tester = new CommandTester((new Application($this->testKernel))->find('betclash:playtest:attend'));
        $tester->execute(
            $options + ['--depuis' => (string) (\time() - 3600), '--attente' => '0', '--intervalle' => '0'],
            ['capture_stderr_separately' => $separately],
        );

        return $tester;
    }

    private function anOpenLobby(): Event
    {
        $event = $this->aDraft();
        self::getContainer()->get(EventSetup::class)->openLobby($event);

        return $event;
    }

    private function aDraft(): Event
    {
        return self::getContainer()->get(EventSetup::class)->create($this->camille, EventDetails::fromForm([
            'name' => 'Tournoi de Noël',
            'starts_at' => '2026-12-19T10:00',
            'ends_at' => '2026-12-20T19:00',
        ], 'Europe/Paris'));
    }
}
