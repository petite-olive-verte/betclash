<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\ChristmasFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Teams\Service\GenerateTeamRound;
use App\Module\Teams\Service\PublishTeamRound;
use App\Module\Teams\Service\WriteSlogan;
use App\Tests\Support\PublishesTeamRounds;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * L'interface des Jeux de Noël Lyve (#298) : à chaque moment de la soirée,
 * ni l'espace commissaire, ni le mur, ni le téléphone ne parlent de duels,
 * de manches, de draft ou de vote du meilleur jeu.
 */
final class ChristmasScreensTest extends WebTestCase
{
    use PublishesTeamRounds;

    private const string DESK_PASSWORD = 'change-moi';

    private const string WALL_TOKEN = 'jeton-de-l-ecran-maitre';

    /** Ce qu'une soirée sans duels ne doit pas montrer, ni le temps d'un jeu. */
    private const string OFF_TOPIC = '/[^.!?«»]*\b(duels?|manches?|draft|capitaines?|1v1|samedi|dimanche|meilleur jeu|jokers?|grilles?|créateurs?|\d+ min)\b[^.!?«»]*/iu';

    private const array DESK = ['direction', '', 'matches', 'teams', 'slogans', 'screen', 'games', 'rankings', 'ceremony'];

    private const array PHONE = ['', 'me', 'rankings', 'games', 'settings', 'slogan', 'slogan-vote'];

    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

    /** @var array<string, list<string>> page => phrases hors sujet */
    private array $found = [];

    /** @var list<string> les adresses vraiment lues, redirections suivies */
    private array $read = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(ChristmasFixtures::class)->load('noel-lyve', 'Noël Lyve-in', 2)['event']->getJoinCode()->value;
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        // Les avatars des joueurs de la soirée sont pris : deux autres.
        $this->joins('Curieuse', 'loup');
        $this->joins('Olive', 'cerf', 'spectator');
        $this->takesTheDesk();

        // Curieuse joue chez les Lutins : son téléphone montre une équipe.
        $event = $this->event();
        self::getContainer()->get(ComposeTeams::class)->assign($event, $this->participant($event, 'Curieuse'), $this->team($event, 'Les Lutins'));
    }

    #[TestDox('Aucun écran de la soirée de Noël ne parle de duels, de manches ou de draft, ni du temps des jeux, du lobby à la cérémonie')]
    public function testNoScreenOfTheEveningTalksAboutDuels(): void
    {
        $this->scans('lobby');
        $this->phases()->start($this->event());
        $this->scans('slogans');

        $event = $this->event();

        foreach (\array_slice(self::getContainer()->get(TeamRepository::class)->ofEvent($event), 0, 2) as $team) {
            self::getContainer()->get(WriteSlogan::class)->byDesk($team, 'Joyeux '.$team->getName());
        }

        $this->phases()->next($this->event());
        $this->scans('matchs, avant le premier tour');
        // Un vrai match aux points, avec ses paris : Pong-œuf. Sans jeu
        // nommé, le tour prendrait la Bataille des ballons, sans marché.
        $event = $this->event();
        $pong = self::getContainer()->get(GameRepository::class)->named($event, 'Pong-œuf');
        self::assertNotNull($pong);
        $round = self::getContainer()->get(PublishTeamRound::class)($event, self::getContainer()->get(GenerateTeamRound::class)($event, $pong->getId()->toRfc4122()));
        $match = $round->getMatches()[0];
        self::opensTheBets($match);
        $market = self::getContainer()->get(MarketRepository::class)->findOneBySubject(SubjectType::TeamMatch, $match->getId(), MarketKind::Winner);
        self::assertNotNull($market);
        $this->scans('matchs, paris ouverts', [
            'desk' => ['/matches/'.$match->getId()->toRfc4122()],
            'phone' => ['/market/'.$market->getId()->toRfc4122()],
            'wall' => [MasterView::TeamMatch],
        ]);
        $this->phases()->next($this->event());
        $this->scans('vote du slogan');
        $this->phases()->next($this->event());
        $this->scans('cérémonie');

        self::assertSame([], $this->found, "Des phrases parlent encore de duels :\n".\print_r($this->found, true));
        // L'accueil du téléphone, qui porte « l'essentiel », a bien été lu.
        self::assertContains('http://localhost/e/'.$this->code, $this->read);
    }

    #[TestDox('Le desk d\'une soirée de Noël refuse d\'envoyer la grille ou un duel au mur, même par un envoi forgé')]
    public function testTheDeskRefusesADuelViewOnTheWall(): void
    {
        $this->as('Olive');
        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/screen');
        self::assertCount(0, $crawler->filter('input[name="view"][value="round"], input[name="view"][value="duel"]'));

        foreach ([MasterView::Round, MasterView::Duel] as $view) {
            $this->client->request('POST', '/e/'.$this->code.'/desk/screen', ['view' => $view->value] + $crawler->filter('form.screen-choice')->first()->form()->getPhpValues());
            self::assertSelectorTextContains('.field__error', 'Cette vue n\'existe pas.');
        }

        self::assertTrue($this->event()->projects(MasterView::Lobby));
    }

    /**
     * @param array{desk?: list<string>, phone?: list<string>, wall?: list<MasterView>} $more les pages propres à ce moment
     */
    private function scans(string $moment, array $more = []): void
    {
        $this->as('Olive');

        foreach ([...\array_map(static fn (string $section): string => '' === $section ? '' : '/'.$section, self::DESK), ...$more['desk'] ?? []] as $path) {
            $this->reads($moment, '/e/'.$this->code.'/desk'.$path);
        }

        $this->as('Curieuse');

        foreach ([...\array_map(static fn (string $page): string => '' === $page ? '' : '/'.$page, self::PHONE), ...$more['phone'] ?? []] as $path) {
            $this->reads($moment, '/e/'.$this->code.$path);
        }

        $this->client->getCookieJar()->clear();
        $this->reads($moment, '/e/'.$this->code.'/master?t='.self::WALL_TOKEN);

        // Le classement au mur, que le desk peut y mettre à tout moment, et
        // les vues propres à ce moment.
        foreach ([MasterView::Ranking, ...$more['wall'] ?? []] as $view) {
            $event = $this->event();
            $event->project($view);
            self::getContainer()->get(EntityManagerInterface::class)->flush();
            $this->reads($moment.' · mur '.$view->value, '/e/'.$this->code.'/master?t='.self::WALL_TOKEN);
        }
    }

    private function reads(string $moment, string $uri): void
    {
        $this->client->followRedirects();
        $crawler = $this->client->request('GET', $uri);
        $this->client->followRedirects(false);

        // Une page qu'on ne lit pas ne prouve rien : chacune s'ouvre.
        self::assertResponseIsSuccessful($moment.' · '.$uri);
        $this->read[] = $this->client->getRequest()->getUri();

        $text = \preg_replace('/\s+/u', ' ', $crawler->filter('body')->text()) ?? '';

        if (\preg_match_all(self::OFF_TOPIC, $text, $matches) > 0) {
            $key = $moment.' · '.\preg_replace('#^/e/[A-Z0-9]+#', '', $uri);
            $this->found[$key] = \array_values(\array_unique(\array_map('trim', $matches[0])));
        }
    }

    /** Relu à chaque geste : le client redémarre le noyau entre deux requêtes. */
    private function phases(): ChangePhase
    {
        return self::getContainer()->get(ChangePhase::class);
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

    private function joins(string $nickname, string $avatar, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => $avatar,
            'role' => $role,
        ]);
        self::assertResponseRedirects(null, null, \strip_tags((string) $this->client->getResponse()->getContent()));
        $this->client->followRedirect();
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }

    private function event(): Event
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function participant(Event $event, string $nickname): Participant
    {
        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['event' => $event, 'nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function team(Event $event, string $name): Team
    {
        foreach (self::getContainer()->get(TeamRepository::class)->ofEvent($event) as $team) {
            if ($name === $team->getName()) {
                return $team;
            }
        }

        self::fail(\sprintf('Pas d\'équipe « %s ».', $name));
    }
}
