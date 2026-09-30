<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\UserRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Core\Service\RestartEvent;
use App\Tests\Support\StartsTheGame;
use App\Tests\Support\UsesTheEditionRules;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * « Mes évènements » (#170) : l'organisateur retrouve ses parties, et
 * seulement les siennes, chacune avec le geste qui lui convient.
 */
final class OrganizerEventsTest extends WebTestCase
{
    use StartsTheGame;
    use UsesTheEditionRules;

    private KernelBrowser $client;

    private User $camille;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = $this->entityManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->camille = $this->account('camille@exemple.fr');
        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox('Sans évènement, la page invite à en créer un')]
    public function testWithoutAnyEventThePageInvitesToCreateOne(): void
    {
        $this->client->request('GET', '/evenements');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Aucun évènement');
        self::assertSelectorExists('a[href="/evenements/nouveau"]');
    }

    #[TestDox("Un compte ne voit que ses évènements, pas ceux d'un autre")]
    public function testAnAccountSeesOnlyItsOwnEvents(): void
    {
        $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $this->ownedBy($this->account('karim@exemple.fr'), 'Tournoi de Karim', 'tournoi-karim');
        $this->load('olympiade-orpheline', 'Olympiade sans propriétaire');

        $this->client->request('GET', '/evenements');

        $cards = $this->client->getCrawler()->filter('.organizer-card');
        self::assertCount(1, $cards);
        self::assertStringContainsString('Olympiade de Camille', $cards->text());
    }

    #[TestDox('Une partie au lobby ouvert se gère, et dit combien elle compte de joueurs')]
    public function testAnOpenGameIsManagedAndCountsItsPlayers(): void
    {
        $event = $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $this->player($event, 'Alice');
        $this->player($event, 'Bob');

        $this->client->request('GET', '/evenements');

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertStringContainsString('Lobby ouvert', $card->text());
        self::assertStringContainsString('2 joueurs', $card->text());
        self::assertStringContainsString('10 & 11 octobre 2026', $card->text());
        self::assertSame('/evenements/'.$event->getJoinCode()->value, $card->selectLink('Gérer')->attr('href'));
    }

    #[TestDox('Une partie lancée se gère aussi, et dit sa phase')]
    public function testARunningGameIsManagedAndSaysItsPhase(): void
    {
        $event = $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $this->player($event, 'Alice');
        $this->player($event, 'Bob');
        self::startTheGame($event);

        $this->client->request('GET', '/evenements');

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertStringContainsString('En cours', $card->text());
        self::assertStringContainsString('Samedi — duels', $card->text());
        self::assertCount(1, $card->selectLink('Gérer'));
    }

    #[TestDox('Une partie arrivée à la cérémonie est terminée, et se relit')]
    public function testAGameThatReachedTheCeremonyIsOverAndCanBeReviewed(): void
    {
        $event = $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $this->player($event, 'Alice');
        $this->player($event, 'Bob');
        self::startTheGame($event);

        while (PhaseKind::Ceremony !== $event->getActivePhase()?->getKind()) {
            self::getContainer()->get(ChangePhase::class)->next($event);
        }

        $this->client->request('GET', '/evenements');

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertStringContainsString('Terminé', $card->text());
        self::assertCount(1, $card->selectLink('Voir les résultats'));
    }

    #[TestDox('Un brouillon se reprend')]
    public function testADraftIsResumed(): void
    {
        $draft = new Event('Tournoi de Noël', '', 'tournoi-noel', 'Europe/Paris', new \DateTimeImmutable('2026-12-19 14:00'), null, JoinCode::random(), self::theEditionRules());
        $draft->giveTo($this->camille);
        $this->entityManager()->persist($draft);
        $this->entityManager()->flush();

        $this->client->request('GET', '/evenements');

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertStringContainsString('Brouillon', $card->text());
        self::assertStringContainsString('19 décembre 2026', $card->text());
        self::assertCount(1, $card->selectLink('Reprendre'));
    }

    #[TestDox("Une partie relancée n'apparaît qu'une fois, sous sa forme vivante")]
    public function testARestartedGameAppearsOnlyOnce(): void
    {
        $event = $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $this->player($event, 'Alice');
        $this->player($event, 'Bob');

        $restart = self::getContainer()->get(RestartEvent::class)($event);

        $this->client->request('GET', '/evenements');

        $cards = $this->client->getCrawler()->filter('.organizer-card');
        self::assertCount(1, $cards);
        self::assertSame('/evenements/'.$restart->getJoinCode()->value, $cards->selectLink('Gérer')->attr('href'));
    }

    #[TestDox("La fiche d'une partie donne son code, et seulement à son organisateur")]
    public function testTheGameSheetGivesItsCodeOnlyToItsOrganizer(): void
    {
        $mine = $this->ownedBy($this->camille, 'Olympiade de Camille', 'olympiade-camille');
        $theirs = $this->ownedBy($this->account('karim@exemple.fr'), 'Tournoi de Karim', 'tournoi-karim');

        $this->client->request('GET', '/evenements/'.$mine->getJoinCode()->value);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', $mine->getJoinCode()->value);

        $this->client->request('GET', '/evenements/'.$theirs->getJoinCode()->value);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox("La commande rattache une partie à un compte, et crée le compte s'il manque")]
    public function testTheCommandAttachesAGameToAnAccountAndCreatesItIfMissing(): void
    {
        $this->load('olympiade-2026', "Olympiade de l'adresse");

        $tester = $this->command();
        $tester->execute(['slug' => 'olympiade-2026', 'email' => 'Ines@Exemple.fr']);

        $tester->assertCommandIsSuccessful();
        $ines = self::getContainer()->get(UserRepository::class)->findOneByEmail(EmailAddress::fromString('ines@exemple.fr'));
        self::assertNotNull($ines);
        $event = self::getContainer()->get(EventRepository::class)->findOneBySlug('olympiade-2026');
        self::assertTrue($event?->isOwnedBy($ines));
    }

    #[TestDox('La commande rattache une partie à un compte qui existe déjà')]
    public function testTheCommandAttachesAGameToAnExistingAccount(): void
    {
        $this->load('olympiade-2026', "Olympiade de l'adresse");

        $this->command()->execute(['slug' => 'olympiade-2026', 'email' => 'camille@exemple.fr']);

        $this->client->request('GET', '/evenements');
        self::assertCount(1, $this->client->getCrawler()->filter('.organizer-card'));
    }

    #[TestDox('La commande refuse un slug inconnu')]
    public function testTheCommandRefusesAnUnknownSlug(): void
    {
        $tester = $this->command();

        self::assertSame(Command::FAILURE, $tester->execute(['slug' => 'nulle-part', 'email' => 'ines@exemple.fr']));
    }

    private function command(): CommandTester
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('Le noyau n\'est pas démarré.'));

        return new CommandTester($application->find('betclash:event:owner'));
    }

    private function ownedBy(User $owner, string $name, string $slug): Event
    {
        $event = $this->load($slug, $name);
        $event->giveTo($owner);
        $this->entityManager()->flush();

        return $event;
    }

    private function load(string $slug, string $name): Event
    {
        return self::getContainer()->get(OlympiadeFixtures::class)->load($slug, $name);
    }

    private function account(string $address): User
    {
        $user = new User(EmailAddress::fromString($address));
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function player(Event $event, string $nickname): void
    {
        $participant = new Participant($event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $event->addParticipant($participant);
        $this->entityManager()->persist($participant);
        $this->entityManager()->flush();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
