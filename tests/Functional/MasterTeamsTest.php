<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Les équipes au mur (MVP-20, artboard « Maître · Draft »).
 *
 * Deux choses à prouver, et il faut les deux : que la vue montre bien les
 * colonnes et le bandeau des restants, et qu'elle **arrive sans qu'on touche
 * au vidéoprojecteur** — le ticket demande un « affichage maître en direct »,
 * et la salle regarde le mur pendant que le commissaire tape.
 */
final class MasterTeamsTest extends WebTestCase
{
    private const string TOKEN = 'jeton-de-l-ecran-maitre';

    private const string PASSWORD = 'change-moi';

    private KernelBrowser $client;

    private string $code;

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Bob', 'Chloé', 'David', 'Eva'] as $nickname) {
            $this->joins($nickname);
        }
    }

    #[TestDox('Sans équipe formée, le mur le dit au lieu de rester vide')]
    public function testWithoutTeamsTheWallSaysSoInsteadOfStayingBlank(): void
    {
        $this->projects();

        self::assertSelectorTextContains('.master-empty', 'pas encore formées');
    }

    #[TestDox('Le mur montre une colonne par équipe, capitaine en tête')]
    public function testTheWallShowsOneColumnPerTeamWithTheCaptainFirst(): void
    {
        $this->forms();

        $crawler = $this->projects();

        self::assertCount(2, $crawler->filter('.master-team'));
        self::assertSelectorTextContains('.master-team__name', 'Équipe Alice');

        $first = $crawler->filter('.master-team')->first();
        self::assertStringContainsString('Alice', $first->filter('.master-team__member')->first()->text());
        self::assertSelectorExists('.master-team__captain');
    }

    #[TestDox('Des équipes nommées : le mur titre « Les équipes », chaque colonne porte la couleur de son rang, sans mention de capitaine')]
    public function testNamedTeamsOnTheWall(): void
    {
        $compose = self::getContainer()->get(ComposeTeams::class);
        $compose->createNamed($this->event(), 'Les Rennes Furieux');
        $compose->createNamed($this->event(), 'Les Lutins');

        $crawler = $this->projects();

        self::assertSelectorTextContains('.master-grid__title', 'Les équipes');
        self::assertSame(
            ['master-team team-hue--1', 'master-team team-hue--2'],
            $crawler->filter('.master-team')->each(static fn (Crawler $column): string => (string) $column->attr('class')),
        );
        self::assertSame(['Les Rennes Furieux', 'Les Lutins'], $crawler->filter('.master-team__name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSelectorNotExists('.master-team__captain');
    }

    #[TestDox('Avec des capitaines, le mur garde le titre « Draft des équipes »')]
    public function testWithCaptainsTheWallKeepsTheDraftTitle(): void
    {
        $this->forms();

        $this->projects();

        self::assertSelectorTextContains('.master-grid__title', 'Draft des équipes');
    }

    #[TestDox('Le mur range ses colonnes par rang de capitaine')]
    public function testTheWallOrdersItsColumnsByCaptainSeed(): void
    {
        $this->forms();

        $names = $this->projects()->filter('.master-team__name')->each(
            static fn (Crawler $node): string => $node->text(),
        );

        self::assertSame(['Équipe Alice', 'Équipe Bob'], $names);
    }

    #[TestDox('Un joueur sans équipe reste au bandeau des restants')]
    public function testAPlayerWithoutATeamStaysInTheRestBand(): void
    {
        $this->forms();

        $crawler = $this->projects();

        self::assertSelectorTextContains('.master-teams__rest', 'Eva');
        self::assertCount(3, $crawler->filter('.master-teams__pill'));
        self::assertSelectorTextContains('.master-grid__meta', '3 encore à placer');
    }

    #[TestDox('Le joueur affecté quitte le bandeau et rejoint sa colonne')]
    public function testTheAssignedPlayerLeavesTheBandAndJoinsTheirColumn(): void
    {
        $this->forms();
        $this->assigns('Eva', 'Équipe Alice');
        $this->assigns('Chloé', 'Équipe Bob');
        $this->assigns('David', 'Équipe Bob');

        $crawler = $this->projects();

        // Le bandeau disparaît quand il ne reste personne à placer.
        self::assertSelectorNotExists('.master-teams__rest');
        self::assertStringContainsString('Eva', $crawler->filter('.master-team')->first()->text());
    }

    #[TestDox('Former les équipes repousse la vue entière du mur, sans ordre de rechargement')]
    public function testFormingTheTeamsPushesTheWholeWallViewWithoutAReloadOrder(): void
    {
        $this->project(MasterView::Draft);
        SpyHub::forget();

        $this->forms();

        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertCount(1, $published);

        $stream = $published[0]->getData();

        // La vue entière, visant la seule cible que le mur porte. Trente
        // téléphones écoutent `state` : un ordre de rechargement les
        // emporterait tous, et la saisie d'une mise avec eux.
        self::assertStringContainsString('target="master-view"', $stream);
        self::assertStringContainsString('Équipe Alice', $stream);
        self::assertStringNotContainsString('<turbo-stream action="refresh"', $stream);
    }

    #[TestDox('Affecter un joueur repousse la vue du mur, avec sa nouvelle colonne')]
    public function testAssigningAPlayerPushesTheWallViewWithTheirNewColumn(): void
    {
        $this->project(MasterView::Draft);
        $this->forms();
        SpyHub::forget();

        $this->assigns('Eva', 'Équipe Alice');

        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertCount(1, $published);
        self::assertStringContainsString('Eva', $published[0]->getData());
    }

    #[TestDox('La saisie du commissaire au desk repeint le mur, sans qu\'on y touche')]
    public function testTheCommissionerTypingAtTheDeskRepaintsTheWall(): void
    {
        // Le seul test qui relie les deux bouts : le commissaire appuie sur
        // *son* écran, en HTTP, et c'est le vidéoprojecteur qui reçoit. Les
        // autres partent du service, et ne diraient donc rien du chemin que
        // la salle emprunte vraiment.
        $this->project(MasterView::Draft);
        $this->takesTheDesk();
        SpyHub::forget();

        $this->client->request('POST', '/e/'.$this->code.'/desk/teams/create', [
            '_csrf_token' => $this->token(),
            'captains' => \array_map(
                fn (string $nickname): string => $this->participant($nickname)->getId()->toRfc4122(),
                ['Alice', 'Bob'],
            ),
        ]);

        self::assertResponseRedirects();

        $published = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertCount(1, $published);
        self::assertStringContainsString('target="master-view"', $published[0]->getData());
        self::assertStringContainsString('Équipe Alice', $published[0]->getData());
    }

    /** Le jeton que la page du desk vient de rendre. */
    private function token(): string
    {
        $value = $this->client->request('GET', '/e/'.$this->code.'/desk/teams')
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    private function takesTheDesk(): void
    {
        $this->joins('Olive', keepSession: true);

        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    /**
     * Les équipes, menées par les premiers entrés.
     *
     * Deux, et non quatre : cinq joueurs ne remplissent pas plus d'équipes à
     * deux joueurs chacune (#137).
     */
    private function forms(): void
    {
        $captains = \array_map(
            fn (string $nickname): Participant => $this->participant($nickname),
            ['Alice', 'Bob'],
        );

        self::getContainer()->get(ComposeTeams::class)->create($this->event(), $captains);
    }

    private function assigns(string $nickname, string $team): void
    {
        $event = $this->event();

        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($event) as $found) {
            if ($found->getName() === $team) {
                self::getContainer()->get(ComposeTeams::class)->assign($event, $this->participant($nickname), $found);

                return;
            }
        }

        self::fail(\sprintf('L\'équipe « %s » n\'existe pas.', $team));
    }

    /** Poser la vue « Équipes » sur la partie, comme le desk le fait. */
    private function project(MasterView $view): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->event()->project($view);
        $entityManager->flush();
        $entityManager->clear();
    }

    /** Le mur, réglé sur les équipes. */
    private function projects(): Crawler
    {
        $this->project(MasterView::Draft);

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)
            ->findOneBy(['event' => $this->event(), 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function joins(string $nickname, bool $keepSession = false): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();

        if (!$keepSession) {
            $this->client->getCookieJar()->clear();
        }
    }
}
