<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\WriteSlogan;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mercure\Update;

/**
 * Composer les équipes nommées avec des cartes et des touches (#295) : « Sans
 * équipe » en haut, une carte par équipe dessous ; on touche un joueur, puis
 * l'équipe où il va.
 */
final class DeskTeamCardsTest extends WebTestCase
{
    use PublishesTeamRounds;

    private const string DESK_PASSWORD = 'change-moi';

    private const array ROSTERS = [
        'Les Rennes' => ['Alice', 'Malo'],
        'Les Lutins' => ['Zoé', 'Lina'],
        'Les Sapins' => ['Bob', 'Nour'],
        'Les Étoiles' => ['Inès', 'Tom'],
    ];

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;
        $this->christmasProgramme();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        // Curieuse et Yann arrivent sans équipe ; Olive tient le desk, en
        // spectatrice.
        foreach ([...\array_merge(...\array_values(self::ROSTERS)), 'Curieuse', 'Yann'] as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive', 'spectator');
        $this->takesTheDesk();

        self::getContainer()->get(ChangePhase::class)->start($this->event());
    }

    #[TestDox('Avant les équipes nommées, l\'écran ne propose ni taille d\'équipe ni capitaines : seulement de nommer une équipe')]
    public function testANamedTeamsEveningHidesTheDraft(): void
    {
        $page = $this->teamsPage()->filter('main')->text();

        self::assertStringContainsString('Une équipe nommée', $page);
        self::assertStringNotContainsString('Joueurs par équipe', $page);
        self::assertStringNotContainsString('Les capitaines', $page);
    }

    #[TestDox('« Sans équipe » en haut, puis une carte par équipe, avec ses joueurs')]
    public function testTheScreenShowsTheUnplacedThenACardPerTeam(): void
    {
        $this->namesTheTeams();
        $crawler = $this->teamsPage();

        self::assertSame(['Sans équipe', 'Les Rennes', 'Les Lutins', 'Les Sapins', 'Les Étoiles'], $crawler->filter('.compose-card__name')->each(
            static fn (Crawler $name): string => \trim($name->text()),
        ));
        self::assertSame(['Curieuse', 'Yann'], $this->chips($crawler, 'Sans équipe'));
        self::assertSame(['Alice', 'Malo'], $this->chips($crawler, 'Les Rennes'));
    }

    #[TestDox('Toucher un joueur, puis une équipe, l\'y place')]
    public function testTappingAPlayerThenATeamPlacesThem(): void
    {
        $this->namesTheTeams();
        $this->teamsPage();
        $crawler = $this->client->clickLink('Curieuse');

        self::assertSelectorTextContains('.compose__hint', 'Curieuse : touche son équipe.');
        $this->client->submit($crawler->selectButton('Placer Curieuse ici — Les Lutins')->form());

        self::assertResponseRedirects('/e/'.$this->code.'/desk/teams');
        $crawler = $this->client->followRedirect();
        self::assertSame(['Zoé', 'Lina', 'Curieuse'], $this->chips($crawler, 'Les Lutins'));
        self::assertSame(['Yann'], $this->chips($crawler, 'Sans équipe'));
        self::assertCount(0, $crawler->filter('.compose-card__target'), 'La touche est consommée.');
    }

    #[TestDox('Toucher un joueur placé, puis « Sans équipe », l\'en sort')]
    public function testTappingAPlacedPlayerThenNoTeamTakesThemOut(): void
    {
        $this->namesTheTeams();
        $this->teamsPage();
        $crawler = $this->client->clickLink('Alice');

        self::assertCount(0, $crawler->filter('button:contains("Placer Alice ici — Les Rennes")'), 'Alice est déjà chez les Rennes.');
        $this->client->submit($crawler->selectButton('Placer Alice ici — Sans équipe')->form());

        $crawler = $this->client->followRedirect();
        self::assertSame(['Malo'], $this->chips($crawler, 'Les Rennes'));
        self::assertSame(['Alice', 'Curieuse', 'Yann'], $this->chips($crawler, 'Sans équipe'));
    }

    #[TestDox('« Répartir au hasard » place tous les joueurs sans équipe, à un joueur près')]
    public function testSpreadingAtRandomPlacesEveryoneEvenly(): void
    {
        $this->namesTheTeams();
        $this->teamsPage();
        $this->client->submitForm('Répartir au hasard');

        $crawler = $this->client->followRedirect();
        self::assertSame([], $this->chips($crawler, 'Sans équipe'));

        $sizes = \array_map(\count(...), self::getContainer()->get(TeamMemberRepository::class)->byTeam($this->event()));
        \sort($sizes);
        self::assertSame([2, 2, 3, 3], $sizes);
        self::assertCount(0, $crawler->filter('button:contains("Répartir au hasard")'), 'Plus personne à répartir.');
    }

    #[TestDox('Les joueurs répartis voient leur téléphone se recharger ; les autres, non')]
    public function testSpreadPlayersGetTheirPhoneRefreshedOthersDoNot(): void
    {
        $this->namesTheTeams();
        SpyHub::forget();

        self::getContainer()->get(ComposeTeams::class)->spread($this->event());

        foreach (['Curieuse', 'Yann'] as $nickname) {
            $pushed = $this->pushedTo($nickname);
            self::assertCount(1, $pushed, $nickname);
            self::assertStringContainsString('<turbo-stream action="refresh">', $pushed[0]->getData());
        }

        self::assertSame([], $this->pushedTo('Alice'));
    }

    #[TestDox('Renommer recharge le téléphone des membres de l\'équipe, et d\'eux seuls')]
    public function testRenamingRefreshesTheMembersPhones(): void
    {
        $this->namesTheTeams();
        SpyHub::forget();

        self::getContainer()->get(ComposeTeams::class)->rename($this->event(), $this->team('Les Lutins'), 'Les Grands Lutins');

        self::assertCount(1, $this->pushedTo('Zoé'));
        self::assertCount(1, $this->pushedTo('Lina'));
        self::assertSame([], $this->pushedTo('Alice'));
    }

    #[TestDox('Une équipe se renomme sur sa carte, et garde ses joueurs')]
    public function testATeamIsRenamedOnItsCardAndKeepsItsPlayers(): void
    {
        $this->namesTheTeams();
        $crawler = $this->teamsPage();
        $this->client->submit($crawler->selectButton('Renommer Les Lutins')->form(), ['name' => 'Les Grands Lutins']);

        $crawler = $this->client->followRedirect();
        self::assertSame(['Zoé', 'Lina'], $this->chips($crawler, 'Les Grands Lutins'));
        self::assertSame(['Zoé', 'Lina'], $this->membersOf('Les Grands Lutins'));
    }

    #[TestDox('Un nom déjà pris se refuse, quelle que soit sa casse')]
    public function testANameAlreadyTakenIsRefused(): void
    {
        $this->namesTheTeams();
        $crawler = $this->teamsPage();
        $this->client->submit($crawler->selectButton('Renommer Les Sapins')->form(), ['name' => 'les rennes']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Une équipe s\'appelle déjà « Les Rennes ».');
        self::assertSame(['Bob', 'Nour'], $this->membersOf('Les Sapins'));
    }

    #[TestDox('Le premier tour publié, les noms ne changent plus : les matchs et leurs marchés les portent')]
    public function testNamesNoLongerChangeOnceARoundIsPublished(): void
    {
        $this->namesTheTeams();
        self::getContainer()->get(ChangePhase::class)->next($this->event());
        self::publishTeamRounds($this->event());

        $crawler = $this->teamsPage();
        self::assertCount(0, $crawler->filter('form[action$="/desk/teams/rename"]'));

        $this->client->request('POST', '/e/'.$this->code.'/desk/teams/rename', [
            '_csrf_token' => $this->token(),
            'team' => $this->team('Les Lutins')->getId()->toRfc4122(),
            'name' => 'Les Grands Lutins',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Le premier tour d\'équipes est publié : les noms des équipes ne changent plus.');
    }

    #[TestDox('Pendant le vote du slogan, rien ne bouge : ni touches, ni répartition, ni nouveau nom')]
    public function testNothingMovesDuringTheSloganVote(): void
    {
        $this->namesTheTeams();
        // Le vote départage au moins deux slogans.
        self::getContainer()->get(WriteSlogan::class)->byMember($this->event(), $this->participant('Alice'), 'Les rennes ne reculent jamais');
        self::getContainer()->get(WriteSlogan::class)->byMember($this->event(), $this->participant('Zoé'), 'Petits mais costauds');
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->next($this->event());
        $phases->next($this->event());

        $crawler = $this->teamsPage();
        self::assertSelectorTextContains('.compose__hint', 'Le vote du slogan est ouvert : les équipes ne bougent plus.');
        self::assertCount(0, $crawler->filter('a.compose-chip'));
        self::assertCount(0, $crawler->filter('button:contains("Répartir au hasard")'));
        self::assertCount(0, $crawler->filter('form[action$="/desk/teams/rename"]'));
        self::assertCount(0, $crawler->filter('form[action$="/desk/teams/name"]'));

        // Les envois forgés se refusent aussi, un par un.
        $gestures = [
            'spread' => [],
            'rename' => ['team' => $this->team('Les Lutins')->getId()->toRfc4122(), 'name' => 'Les Grands Lutins'],
            'name' => ['name' => 'Les Retardataires'],
        ];

        foreach ($gestures as $route => $payload) {
            $this->client->request('POST', '/e/'.$this->code.'/desk/teams/'.$route, ['_csrf_token' => $this->token()] + $payload);

            self::assertResponseStatusCodeSame(422, $route);
            self::assertSelectorTextContains('.field__error', 'Le vote du slogan est ouvert : les équipes ne changent plus.');
        }

        self::assertSame(['Zoé', 'Lina'], $this->membersOf('Les Lutins'));
        self::assertCount(4, self::getContainer()->get(TeamRepository::class)->ofEvent($this->event()));
    }

    #[TestDox('Le guide de l\'espace commissaire explique le geste : nommer, toucher un joueur puis sa carte, ou répartir au hasard')]
    public function testTheDeskGuideExplainsTheGesture(): void
    {
        $this->namesTheTeams();
        $this->as('Olive');
        $guide = \preg_replace('/\s+/u', ' ', $this->client->request('GET', '/e/'.$this->code.'/desk/direction')->filter('body')->text()) ?? '';

        self::assertStringContainsString('Nomme chaque équipe, puis touche un joueur et sa carte, ou « Répartir au hasard ». 4 équipes, 2 joueurs encore sans équipe.', $guide);
    }

    /** @return list<Update> */
    private function pushedTo(string $nickname): array
    {
        return SpyHub::on(Topic::participant($this->event()->getId(), $this->participant($nickname)->getId()));
    }

    private function teamsPage(): Crawler
    {
        $this->as('Olive');
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/teams');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Les joueurs de cette carte, dans l'ordre de l'écran.
     *
     * @return list<string>
     */
    private function chips(Crawler $crawler, string $card): array
    {
        return $crawler->filter('.compose-card')->reduce(
            static fn (Crawler $node): bool => \trim($node->filter('.compose-card__name')->text()) === $card,
        )->filter('.compose-chip')->each(static fn (Crawler $chip): string => \trim($chip->filter('.compose-chip__name')->text()));
    }

    /** @return list<string> */
    private function membersOf(string $name): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $members = self::getContainer()->get(TeamMemberRepository::class)->byTeam($this->event())[$this->team($name)->getId()->toRfc4122()] ?? [];

        return \array_map(static fn ($member): string => $member->getParticipant()->getNickname(), $members);
    }

    private function namesTheTeams(): void
    {
        $compose = self::getContainer()->get(ComposeTeams::class);

        foreach (self::ROSTERS as $name => $players) {
            $team = $compose->createNamed($this->event(), $name);

            foreach ($players as $nickname) {
                $compose->assign($this->event(), $this->participant($nickname), $team);
            }
        }
    }

    private function token(): string
    {
        // Le jeton du desk, pris sur l'onglet Écran : pendant le vote, l'écran
        // des équipes n'a plus aucun formulaire.
        $value = $this->client->request('GET', '/e/'.$this->code.'/desk/screen')
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    /** Le programme de Noël : Slogans, Matchs d'équipe, Vote du slogan, Cérémonie. */
    private function christmasProgramme(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $event = $this->event();
        $positions = [];

        foreach ($event->getPhases() as $phase) {
            if (\in_array($phase->getKind(), [PhaseKind::Duels, PhaseKind::Vote], true)) {
                $positions[$phase->getKind()->value] = $phase->getPosition();
                $event->getPhases()->removeElement($phase);
                $entityManager->remove($phase);
            }
        }

        $entityManager->flush();
        \assert(isset($positions['duels'], $positions['vote']));

        foreach ([[PhaseKind::Slogans, 'Slogans', $positions['duels']], [PhaseKind::SloganVote, 'Vote du slogan', $positions['vote']]] as [$kind, $label, $position]) {
            $phase = new Phase($event, $position, $kind, $label);
            $event->addPhase($phase);
            $entityManager->persist($phase);
        }

        $entityManager->flush();
    }

    private function team(string $name): Team
    {
        $team = self::getContainer()->get(TeamRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Team::class, $team);

        return $team;
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy([]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function takesTheDesk(): void
    {
        $this->as('Olive');
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::DESK_PASSWORD]);
        $this->client->followRedirect();
        $this->phones['Olive'] = $this->client->getCookieJar()->all();
    }

    private function as(string $nickname): void
    {
        $this->client->getCookieJar()->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
