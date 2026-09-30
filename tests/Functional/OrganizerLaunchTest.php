<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * La fin du parcours de l'organisateur (#175) : le récap ouvre le lobby, le
 * tableau de bord suit les arrivées et lance la partie.
 */
final class OrganizerLaunchTest extends WebTestCase
{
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

        $this->camille = new User(EmailAddress::fromString('camille@exemple.fr'));
        $entityManager->persist($this->camille);
        $entityManager->flush();
        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox('Le récap rend une ligne par étape, et le code de la partie')]
    public function testTheRecapRendersOneLinePerStepAndTheCode(): void
    {
        $draft = $this->aDraftReadyToOpen();

        $this->client->request('GET', $this->step($draft, 'recap'));

        self::assertResponseIsSuccessful();
        foreach (['Évènement', 'Format', 'Points', 'Jetons', 'Jeux', 'Organisation'] as $line) {
            self::assertSelectorTextContains('.organizer-recap', $line);
        }
        self::assertSelectorTextContains('.organizer-recap', 'Tournoi de Noël');
        self::assertSelectorTextContains('.organizer-code__value', $draft->getJoinCode()->value);
    }

    #[TestDox('« Ouvrir le lobby » rend la partie joignable par son code et mène au tableau de bord')]
    public function testOpeningTheLobbyMakesTheGameJoinableAndLeadsToTheDashboard(): void
    {
        $draft = $this->aDraftReadyToOpen();
        $this->client->request('GET', $this->step($draft, 'recap'));

        $this->client->submitForm('Ouvrir le lobby');

        self::assertResponseRedirects('/evenements/'.$draft->getJoinCode()->value);
        self::assertSame(EventStatus::Open, $this->reloaded($draft)->getStatus());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.organizer-overview', 'Lobby ouvert');

        $this->client->request('GET', '/j/'.$draft->getJoinCode()->value);
        self::assertResponseIsSuccessful();
    }

    #[TestDox("Quand l'organisateur choisit la liste, un brouillon sans jeu de duel ne s'ouvre pas, et l'écran dit pourquoi")]
    public function testADraftWithoutADuelGameDoesNotOpenAndTheScreenSaysWhy(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'jeux'));
        $this->client->submitForm('Continuer', ['games_mode' => 'organizer']);

        $this->client->request('GET', $this->step($draft, 'recap'));

        self::assertSelectorTextContains('.organizer-missing', 'jeu de duel');
        self::assertSelectorNotExists('button[value="open"]:not([disabled])');

        $this->client->request('POST', $this->step($draft, 'recap'), ['action' => 'open', '_csrf_token' => $this->csrf()]);
        self::assertSame(EventStatus::Draft, $this->reloaded($draft)->getStatus());
    }

    #[TestDox('Le tableau de bord compte la salle et montre les derniers arrivés')]
    public function testTheDashboardCountsTheRoomAndShowsTheLatestArrivals(): void
    {
        $event = $this->anOpenGame();
        $this->joins($event, 'Alice');
        $this->joins($event, 'Bob');

        $this->client->request('GET', '/evenements/'.$event->getJoinCode()->value);

        self::assertSelectorTextContains('.organizer-stat', '2');
        self::assertSelectorTextContains('.organizer-arrivals', 'Alice');
        self::assertSelectorTextContains('.organizer-arrivals li:first-child', 'Bob');
        self::assertSelectorTextContains('.organizer-arrivals', 'à l\'instant');

        self::assertSelectorTextContains('.organizer-next', 'Duels');

        // Le cadre de la salle se recharge seul : il répond aussi à part.
        $this->client->request('GET', '/evenements/'.$event->getJoinCode()->value.'/salle');
        self::assertSelectorExists('turbo-frame#organizer-room');
    }

    #[TestDox('« Lancer la partie » passe par l\'écran qui engage, puis ouvre la première phase')]
    public function testLaunchingGoesThroughTheEngageScreenThenOpensTheFirstPhase(): void
    {
        $event = $this->anOpenGame();
        $this->joins($event, 'Alice');
        $this->joins($event, 'Bob');
        $this->client->request('GET', '/evenements/'.$event->getJoinCode()->value);

        $this->client->clickLink('Lancer la partie');
        self::assertSelectorTextContains('h1', 'Lancer la partie');
        $this->client->submitForm('Lancer');

        self::assertResponseRedirects('/evenements/'.$event->getJoinCode()->value);
        $event = $this->reloaded($event);
        self::assertTrue($event->isRunning());
        $first = $event->getPhases()->first();
        self::assertNotFalse($first);
        self::assertSame(PhaseStatus::Active, $first->getStatus());

        $this->client->followRedirect();
        self::assertSelectorExists('a[href="/evenements/'.$event->getJoinCode()->value.'/desk"]');
    }

    #[TestDox("Une partie à moins de deux participants ne se lance pas, et l'écran dit pourquoi")]
    public function testAGameWithFewerThanTwoParticipantsDoesNotLaunch(): void
    {
        $event = $this->anOpenGame();
        $this->client->request('GET', '/evenements/'.$event->getJoinCode()->value.'/lancer');

        $this->client->submitForm('Lancer');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.organizer-error', 'deux participants');
        self::assertFalse($this->reloaded($event)->isRunning());
    }

    #[TestDox('Quand les joueurs proposent, le lobby s\'ouvre sans jeu : ils les amènent au desk')]
    public function testWhenPlayersProposeTheLobbyOpensWithoutGames(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'recap'));

        $this->client->submitForm('Ouvrir le lobby');

        self::assertSame(EventStatus::Open, $this->reloaded($draft)->getStatus());
    }

    #[TestDox('Le tableau de bord dit d\'avance ce qui empêche de lancer')]
    public function testTheDashboardSaysInAdvanceWhatPreventsTheLaunch(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'recap'));
        $this->client->submitForm('Ouvrir le lobby');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.organizer-next', 'au moins 3');
    }

    #[TestDox('Sans vote, une partie à un seul jeu se lance : le minimum de trois jeux ne vaut que pour le scrutin')]
    public function testWithoutVoteAOneGameGameLaunches(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'format'));
        $this->client->submitForm('Retirer « Draft des équipes »');
        $this->client->followRedirect();
        $this->client->submitForm('Retirer « Matchs d\'équipe »');
        $this->client->request('GET', $this->step($draft, 'jeux'));
        $this->client->submitForm('Ajouter ce jeu', [
            'games_mode' => 'organizer',
            'game[name]' => 'Mölkky', 'game[format]' => 'duel', 'game[duration]' => '10',
            'game[material]' => 'Des quilles', 'game[rules]' => 'On vise.', 'game[win]' => '50 points',
        ]);
        $this->client->request('GET', $this->step($draft, 'recap'));
        $this->client->submitForm('Ouvrir le lobby');
        $this->joins($draft, 'Alice');
        $this->joins($draft, 'Bob');

        $this->client->request('GET', '/evenements/'.$draft->getJoinCode()->value.'/lancer');
        $this->client->submitForm('Lancer');

        self::assertTrue($this->reloaded($draft)->isRunning());
    }

    #[TestDox('Un compte étranger à la partie ne la lance pas, ni ne voit sa salle')]
    public function testAForeignAccountNeitherLaunchesTheGameNorSeesItsRoom(): void
    {
        $event = $this->anOpenGame();
        $this->joins($event, 'Alice');
        $this->joins($event, 'Bob');
        $stranger = new User(EmailAddress::fromString('karim@exemple.fr'));
        $this->entityManager()->persist($stranger);
        $this->entityManager()->flush();
        $this->client->loginUser($stranger, 'organizer');
        $code = $event->getJoinCode()->value;

        $this->client->request('GET', '/evenements/'.$code.'/lancer');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request('POST', '/evenements/'.$code.'/lancer', ['engage' => 'launch']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request('GET', '/evenements/'.$code.'/salle');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertFalse($this->reloaded($event)->isRunning());
    }

    private function anOpenGame(): Event
    {
        $draft = $this->aDraftReadyToOpen();
        $this->client->request('GET', $this->step($draft, 'recap'));
        $this->client->submitForm('Ouvrir le lobby');

        return $this->reloaded($draft);
    }

    private function aDraftReadyToOpen(): Event
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'jeux'));
        $this->client->submitForm('Reprendre les jeux de l\'Olympiade');

        return $draft;
    }

    private function aDraft(): Event
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', [
            'name' => 'Tournoi de Noël',
            'subtitle' => '',
            'starts_at' => '2026-12-19T10:00',
            'ends_at' => '2026-12-20T19:00',
            'venue' => '',
        ]);

        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['name' => 'Tournoi de Noël']);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function joins(Event $event, string $nickname): void
    {
        $event = $this->reloaded($event);
        $participant = new Participant($event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $event->addParticipant($participant);
        $this->entityManager()->persist($participant);
        $this->entityManager()->flush();
    }

    private function csrf(): string
    {
        return (string) $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
    }

    private function step(Event $event, string $slug): string
    {
        return '/evenements/'.$event->getJoinCode()->value.'/assistant/'.$slug;
    }

    private function reloaded(Event $event): Event
    {
        $this->entityManager()->clear();
        $reloaded = self::getContainer()->get(EventRepository::class)->find($event->getId());
        self::assertInstanceOf(Event::class, $reloaded);

        return $reloaded;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
