<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Service\CaptainDraft;
use App\Module\Teams\Service\ComposeTeams;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * Le draft des capitaines sur les téléphones (#193, artboard « Joueur ·
 * Draft capitaine ») : chacun son tour, en serpent, le dernier capitaine
 * d'abord.
 */
final class CaptainDraftTest extends WebTestCase
{
    use StartsTheGame;

    private const array ROOM = ['Alice', 'Bob', 'Chloé', 'Dan', 'Émile', 'Farid'];

    private KernelBrowser $client;

    private string $code;

    private Uuid $eventId;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->eventId = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (self::ROOM as $nickname) {
            $this->joins($nickname);
        }

        // Le samedi se ferme, la phase des équipes s'ouvre et le draft avec
        // elle ; Alice et Bob sont nommés capitaines, Alice au premier rang.
        self::startTheGame($this->event());
        self::getContainer()->get(ChangePhase::class)->next($this->event());
        self::getContainer()->get(ComposeTeams::class)->create($this->event(), [$this->participant('Alice'), $this->participant('Bob')]);
    }

    #[TestDox('Une équipe nommée ferme le draft : aucun téléphone n\'annonce de tour, et l\'accueil s\'ouvre')]
    public function testANamedTeamClosesTheDraft(): void
    {
        self::getContainer()->get(ComposeTeams::class)->createNamed($this->event(), 'Les Retardataires');

        self::assertFalse(self::getContainer()->get(CaptainDraft::class)->isOpen($this->event()));

        $this->opens('Chloé');
        self::assertSelectorNotExists('.draft-call');
    }

    #[TestDox('Le dernier capitaine choisit le premier : son téléphone dit « C\'est à toi »')]
    public function testTheLastCaptainPicksFirst(): void
    {
        $this->opens('Bob');
        self::assertSelectorTextContains('.draft-call', 'Draft : c\'est à toi');

        $this->client->request('GET', '/e/'.$this->code.'/draft');
        self::assertSelectorTextContains('.draft__banner--mine', 'C\'est à toi');
        self::assertSelectorTextContains('.draft__meta', 'Choix 1 / 4');

        $this->opens('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/draft');
        self::assertSelectorTextContains('.draft__banner', 'Équipe Bob choisit');
        self::assertSelectorNotExists('a.draft__player');
    }

    #[TestDox('Le capitaine choisit, confirme, et le tour passe ; tous les téléphones rechargent leur cadre')]
    public function testTheCaptainPicksConfirmsAndTheTurnPasses(): void
    {
        $this->opens('Bob');
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/draft');
        $this->client->click($crawler->filter('a.draft__player')->reduce(static fn ($link): bool => \str_contains($link->text(), 'Chloé'))->link());

        self::assertSelectorTextContains('.draft__confirm', 'Prendre Chloé dans Équipe Bob ?');

        SpyHub::forget();
        $this->client->submitForm('Confirmer Chloé');
        $this->client->followRedirect();

        self::assertSame('Équipe Bob', $this->teamOf('Chloé'));
        self::assertSelectorTextContains('.draft__banner', 'Équipe Alice choisit');

        $pulse = \implode('', \array_map(static fn (Update $update): string => $update->getData(), SpyHub::on(Topic::state($this->eventId))));
        self::assertStringContainsString('target="draft-pulse"', $pulse);
    }

    #[TestDox('Hors de son tour, un capitaine est refusé ; un joueur déjà pris aussi')]
    public function testOutOfTurnOrTakenIsRefused(): void
    {
        $this->opens('Alice');
        $this->client->request('POST', '/e/'.$this->code.'/draft/pick', [
            '_csrf_token' => 'x',
            'player' => $this->participant('Chloé')->getId()->toRfc4122(),
        ]);
        self::assertResponseStatusCodeSame(422);

        // Le service le dit avec ses mots, quel que soit le jeton.
        try {
            self::getContainer()->get(CaptainDraft::class)->pick($this->event(), $this->participant('Alice'), $this->participant('Chloé'));
            self::fail('Alice a choisi hors de son tour.');
        } catch (InvalidTeam $refusal) {
            self::assertSame('Ce n\'est pas ton tour : Équipe Bob choisit.', $refusal->getMessage());
        }

        $draft = self::getContainer()->get(CaptainDraft::class);
        $draft->pick($this->event(), $this->participant('Bob'), $this->participant('Chloé'));

        try {
            $draft->pick($this->event(), $this->participant('Alice'), $this->participant('Chloé'));
            self::fail('Chloé a été prise deux fois.');
        } catch (InvalidTeam $refusal) {
            self::assertSame('Chloé n\'est plus libre.', $refusal->getMessage());
        }
    }

    #[TestDox('Le commissaire place un joueur à la main : le draft compte ce choix')]
    public function testAManualAssignmentCountsAsAPick(): void
    {
        $compose = self::getContainer()->get(ComposeTeams::class);
        $members = self::getContainer()->get(TeamMemberRepository::class);
        $bobsTeam = $members->of($this->event(), $this->participant('Bob'))?->getTeam();
        self::assertNotNull($bobsTeam);

        $compose->assign($this->event(), $this->participant('Dan'), $bobsTeam);

        $this->opens('Alice');
        $this->client->request('GET', '/e/'.$this->code.'/draft');
        self::assertSelectorTextContains('.draft__banner--mine', 'C\'est à toi');
        self::assertSelectorTextContains('.draft__meta', 'Choix 2 / 4');
    }

    private function teamOf(string $nickname): ?string
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(TeamMemberRepository::class)->of($this->event(), $this->participant($nickname))?->getTeam()->getName();
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EntityManagerInterface::class)->find(Event::class, $this->eventId);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function opens(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', '/e/'.$this->code);
        self::assertResponseIsSuccessful();
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => Avatars::next(), 'role' => 'player']);
        $this->client->followRedirect();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
