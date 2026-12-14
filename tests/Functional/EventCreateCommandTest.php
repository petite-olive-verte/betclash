<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\UserRepository;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Créer une partie depuis la console (#302) : le brouillon que l'assistant
 * aurait créé, pour un organisateur qui le reprend ensuite sur le web.
 */
final class EventCreateCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    #[TestDox('La soirée de Noël naît en brouillon, montée comme par l\'assistant, et appartient à un compte créé pour l\'occasion')]
    public function testTheChristmasEveningIsBornAsADraftForANewAccount(): void
    {
        $command = $this->command();
        $command->execute([
            'email' => 'olivier@exemple.fr',
            'name' => 'Jeux de Noël Lyve-in',
            '--debut' => '2026-12-15T18:00',
            '--fin' => '2026-12-15T23:00',
            '--mode' => 'christmas_lyve',
            '--lieu' => 'Lyon',
        ]);

        $command->assertCommandIsSuccessful();
        $event = $this->only();
        $owner = self::getContainer()->get(UserRepository::class)->findOneByEmail(EmailAddress::fromString('olivier@exemple.fr'));

        self::assertInstanceOf(User::class, $owner);
        self::assertSame($owner->getId()->toRfc4122(), $event->getOwner()?->getId()->toRfc4122());
        self::assertSame(EventStatus::Draft, $event->getStatus());
        self::assertSame(EventMode::ChristmasLyve, $event->getMode());
        self::assertSame('Lyon', $event->getVenue());
        self::assertSame('2026-12-15 18:00', $event->getStartsAt()->setTimezone(new \DateTimeZone($event->getTimezone()))->format('Y-m-d H:i'));
        self::assertSame(
            [PhaseKind::Slogans, PhaseKind::TeamMatches, PhaseKind::SloganVote, PhaseKind::Ceremony],
            \array_map(static fn (Phase $phase): PhaseKind => $phase->getKind(), $event->getPhases()->toArray()),
        );
        self::assertCount(3, self::getContainer()->get(GameRepository::class)->catalogue($event));
        self::assertSame(['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'], $event->getRules()->titles);
        self::assertStringContainsString($event->getJoinCode()->value, $command->getDisplay());
        self::assertStringContainsString('/evenements/'.$event->getJoinCode()->value.'/assistant/', $command->getDisplay());
    }

    #[TestDox('Un compte existant reçoit la partie, et le mode par défaut est l\'Olympiade')]
    public function testAnExistingAccountGetsAnOlympiadeByDefault(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = new User(EmailAddress::fromString('camille@exemple.fr'));
        $entityManager->persist($owner);
        $entityManager->flush();

        $command = $this->command();
        $command->execute(['email' => 'camille@exemple.fr', 'name' => 'Tournoi', '--debut' => '2026-12-19T10:00', '--fin' => '2026-12-20T19:00']);

        $command->assertCommandIsSuccessful();
        self::assertSame(EventMode::Olympiade, $this->only()->getMode());
        self::assertSame($owner->getId()->toRfc4122(), $this->only()->getOwner()?->getId()->toRfc4122());
        self::assertCount(1, self::getContainer()->get(UserRepository::class)->findAll());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'mode inconnu' => [['--mode' => 'kermesse'], 'kermesse'];
        yield 'adresse illisible' => [['email' => 'pas-une-adresse'], 'adresse'];
        yield 'date illisible' => [['--debut' => 'mardi soir'], 'début'];
        yield 'fin avant le début' => [['--fin' => '2026-12-15T17:00'], 'La fin vient après le début'];
    }

    /**
     * @param array<string, string> $change
     */
    #[TestDox('Une saisie fausse est refusée, et rien n\'est créé : $_dataName')]
    #[DataProvider('refusals')]
    public function testAWrongInputCreatesNothing(array $change, string $said): void
    {
        $command = $this->command();
        $code = $command->execute($change + ['email' => 'olivier@exemple.fr', 'name' => 'Noël', '--debut' => '2026-12-15T18:00', '--fin' => '2026-12-15T23:00', '--mode' => 'christmas_lyve']);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString($said, $command->getDisplay());
        self::assertSame([], self::getContainer()->get(EventRepository::class)->findAll());
        self::assertSame([], self::getContainer()->get(UserRepository::class)->findAll());
    }

    private function only(): Event
    {
        $events = self::getContainer()->get(EventRepository::class)->findAll();
        self::assertCount(1, $events);

        return $events[0];
    }

    private function command(): CommandTester
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('Le noyau n\'est pas démarré.'));

        return new CommandTester($application->find('betclash:event:create'));
    }
}
