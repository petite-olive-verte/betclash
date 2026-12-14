<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Domain\MarketKind;
use App\Module\Betting\Domain\MarketStatus;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Betting\Entity\Market;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Repository\GameRepository;
use App\Module\Teams\Domain\TeamMatchStatus;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Repository\TeamMatchRepository;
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

/**
 * Le moment des paris d'un match d'équipe (#294) : le desk ouvre les paris
 * au mur, la salle parie depuis ses téléphones, puis un seul geste ferme le
 * guichet et lance le match.
 */
final class TeamMatchBetsMomentTest extends WebTestCase
{
    use PublishesTeamRounds;

    private const string PASSWORD = 'change-moi';

    private const string MASTER_TOKEN = 'jeton-de-l-ecran-maitre';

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

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Malo', 'Zoé', 'Lina'] as $nickname) {
            $this->joins($nickname);
        }

        $this->joins('Olive');
        $this->takesTheDesk();

        $this->composes(['Alice', 'Malo'], ['Zoé', 'Lina']);
        $this->playsTeamGamesOnPoints(bets: true);
        $this->reachesTheTeamMatchesPhase();
    }

    #[TestDox('Un match publié n\'a pas encore de marché : le desk propose « Ouvrir les paris au mur », et le mur l\'annonce')]
    public function testAPublishedMatchWaitsForItsBettingMoment(): void
    {
        $this->as('Olive');
        $crawler = $this->client->request('GET', $this->sheet());

        self::assertNull($this->market());
        self::assertSame(['Ouvrir les paris au mur'], $this->buttons($crawler));
        self::assertCount(0, $crawler->filter('input[name="score_a"]'), 'La saisie attend le lancement.');

        $this->event()->followMatch(null);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertStringContainsString('Les paris ouvrent juste avant le match.', $this->wall()->filter('.master-duel__nomarket')->text());
    }

    #[TestDox('Ouvrir les paris ouvre le marché du match ; le mur passe sur lui, paris ouverts, et le desk propose de les fermer en lançant le match')]
    public function testOpeningTheBetsPutsTheMatchOnTheWall(): void
    {
        $this->as('Olive');
        $this->openBets();

        self::assertResponseRedirects($this->sheet());
        self::assertSame(MarketStatus::Open, $this->market()?->getStatus());

        $sheet = $this->client->request('GET', $this->sheet());
        self::assertSame(['Fermer les paris et lancer le match'], $this->buttons($sheet));
        self::assertCount(0, $sheet->filter('input[name="score_a"]'), 'La saisie attend le lancement.');

        $wall = $this->wall();
        self::assertStringContainsString('Paris ouverts', $wall->filter('.master-duel__round')->text());
        self::assertSelectorTextContains('.master-match__call', 'Pariez sur vos téléphones');
    }

    #[TestDox('Paris ouverts, le téléphone du public les annonce avec son bouton ; celui d\'un joueur du match, non')]
    public function testThePhonesOfTheCrowdAreCalledToBet(): void
    {
        $this->as('Olive');
        $this->openBets();

        $crowd = $this->client->request('GET', '/e/'.$this->code);
        self::assertStringContainsString('Paris ouverts', $crowd->filter('#ton-match')->text());
        self::assertSame('Parie sur ce match', \trim($crowd->filter('#ton-match a.button')->text()));

        $this->as('Alice');
        $member = $this->client->request('GET', '/e/'.$this->code);
        self::assertStringNotContainsString('Paris ouverts', $member->filter('#ton-match')->text());
        self::assertCount(0, $member->filter('#ton-match a.button'));
    }

    #[TestDox('« Fermer les paris et lancer le match » ferme le guichet et lance le match')]
    public function testClosingTheBetsLaunchesTheMatch(): void
    {
        $this->as('Olive');
        $this->openBets();
        $this->kicksOff();

        self::assertSame(TeamMatchStatus::Running, $this->match()->getStatus());
        self::assertSame(MarketStatus::Closed, $this->market()?->getStatus());
        // Le mur suit le match en cours, et la feuille offre enfin la saisie.
        self::assertSame('Match 1 · En cours', \trim($this->wall()->filter('.master-duel__round')->text()));
        self::assertCount(1, $this->client->request('GET', $this->sheet())->filter('input[name="score_a"]'));
    }

    #[TestDox('Ouvrir puis fermer les paris repeint le mur et le téléphone du public, sans recharger')]
    public function testOpeningAndClosingTheBetsArePushedToTheWallAndThePhones(): void
    {
        $this->as('Olive');
        SpyHub::forget();
        $this->openBets();

        $wall = SpyHub::on(Topic::state($this->event()->getId()));
        self::assertNotEmpty($wall);
        self::assertStringContainsString('Pariez sur vos téléphones', \end($wall)->getData());
        self::assertStringContainsString('Paris ouverts', $this->lastPushTo('Olive'));
        self::assertStringNotContainsString('Paris ouverts', $this->lastPushTo('Alice'));

        SpyHub::forget();
        $this->kicksOff();

        self::assertStringNotContainsString('Paris ouverts', $this->lastPushTo('Olive'));
        self::assertStringContainsString('Les paris sont fermés', $this->lastPushTo('Olive'));
    }

    #[TestDox('Les paris d\'un match ne s\'ouvrent pas pendant qu\'un autre se joue')]
    public function testTheBetsDoNotOpenWhileAnotherMatchIsPlayed(): void
    {
        $this->as('Olive');
        $this->openBets();
        $this->kicksOff();
        $second = $this->nextMatch();

        $this->client->request('POST', $this->sheetOf($second).'/open-bets', ['_csrf_token' => $this->tokenOf($second)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le match 1 se joue encore : ouvre ces paris quand il est fini.');
        self::assertTrue($this->fresh($second)->canOpenBets());
    }

    #[TestDox('Les paris d\'un match ne s\'ouvrent qu\'une fois')]
    public function testTheBetsOpenOnlyOnce(): void
    {
        $this->as('Olive');
        $this->openBets();
        $this->openBets();

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Les paris de ce match sont déjà ouverts.');
    }

    #[TestDox('Un jeu sans paris n\'a pas de moment des paris : le desk lance le match directement, et l\'ouverture est refusée')]
    public function testAGameWithoutBetsLaunchesDirectly(): void
    {
        $this->playsTeamGamesOnPoints(bets: false);
        // Le tour suivant, sur un jeu désormais sans paris.
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $match = $this->match();
        self::assertTrue($match->opensBets(), 'Le match déjà publié garde le réglage de sa publication.');

        $this->as('Olive');
        $this->kicksOff();
        $this->recordsPoints($match);
        $withoutBets = $this->nextMatch();
        self::assertFalse($withoutBets->opensBets());

        self::assertSame(['Lancer le match'], $this->buttons($this->client->request('GET', $this->sheetOf($withoutBets))));

        $this->client->request('POST', $this->sheetOf($withoutBets).'/open-bets', ['_csrf_token' => $this->tokenOf($withoutBets)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Ce jeu se joue sans paris');
    }

    #[TestDox('Le guide du desk dit, pour chaque match, d\'ouvrir les paris au mur, puis de les fermer en lançant le match')]
    public function testTheDeskGuideWalksThroughTheBettingMoment(): void
    {
        $this->as('Olive');
        $guide = $this->client->request('GET', '/e/'.$this->code.'/desk/direction')->filter('body')->text();

        self::assertStringContainsString('Ouvrir les paris au mur', $guide);
        self::assertStringContainsString('Avant chaque match : le mur appelle à parier, la salle parie sur ses téléphones.', $guide);
        self::assertStringContainsString('Fermer les paris et lancer le match', $guide);
    }

    /** Le dernier fragment poussé sur le canal privé de ce joueur. */
    private function lastPushTo(string $nickname): string
    {
        $pushed = SpyHub::on(Topic::participant($this->event()->getId(), $this->participant($nickname)->getId()));
        self::assertNotEmpty($pushed, \sprintf('Rien n\'est parti vers le téléphone de %s.', $nickname));

        return \end($pushed)->getData();
    }

    /**
     * Les boutons du moment des paris, sur la feuille du match.
     *
     * @return list<string>
     */
    private function buttons(Crawler $sheet): array
    {
        return $sheet->filter('form[action$="/open-bets"] button, form[action$="/kick-off"] button')
            ->each(static fn (Crawler $button): string => \trim($button->text()));
    }

    private function recordsPoints(TeamMatch $match): void
    {
        self::getContainer()->get(\App\Module\Teams\Service\RecordTeamMatchPoints::class)($this->fresh($match), 20, 10);
    }

    /** Le tour suivant publié, et son match. */
    private function nextMatch(): TeamMatch
    {
        $published = self::publishTeamRounds($this->event());
        self::assertCount(1, $published);

        return $published[0];
    }

    private function fresh(TeamMatch $match): TeamMatch
    {
        $fresh = self::getContainer()->get(TeamMatchRepository::class)->find($match->getId());
        self::assertInstanceOf(TeamMatch::class, $fresh);

        return $fresh;
    }

    private function sheetOf(TeamMatch $match): string
    {
        return '/e/'.$this->code.'/desk/matches/'.$match->getId()->toRfc4122();
    }

    private function tokenOf(TeamMatch $match): string
    {
        $value = $this->client->request('GET', $this->sheetOf($match))
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    private function kicksOff(): void
    {
        $this->client->request('POST', $this->sheet().'/kick-off', ['_csrf_token' => $this->token()]);
    }

    /** L'organisateur règle les jeux d'équipe « Points », avec ou sans paris (#276). */
    private function playsTeamGamesOnPoints(bool $bets): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (self::getContainer()->get(GameRepository::class)->catalogue($this->event()) as $game) {
            if (GameFormat::Team === $game->getFormat()) {
                $game->configure(ScoringMode::Points, $bets);
            }
        }

        $entityManager->flush();
    }

    /** Le premier match publié, relu en base. */
    private function match(): TeamMatch
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $matches = self::getContainer()->get(TeamMatchRepository::class)->ofEvent($this->event());
        self::assertNotEmpty($matches);

        return $matches[0];
    }

    private function market(): ?Market
    {
        return self::getContainer()->get(MarketRepository::class)
            ->findOneBySubject(SubjectType::TeamMatch, $this->match()->getId(), MarketKind::Winner);
    }

    private function sheet(): string
    {
        return '/e/'.$this->code.'/desk/matches/'.$this->match()->getId()->toRfc4122();
    }

    /** Le jeton que la feuille vient de rendre, tel qu'un navigateur le renverrait. */
    private function token(): string
    {
        $value = $this->client->request('GET', $this->sheet())
            ->filter('input[name="_csrf_token"]')->first()->attr('value');
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param list<string> ...$rosters
     */
    private function composes(array ...$rosters): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $seed = 1;

        foreach ($rosters as $roster) {
            $team = null;

            foreach ($roster as $nickname) {
                $player = $this->participant($nickname);
                $team ??= new Team($this->event(), $player, $seed);
                $entityManager->persist($team);
                $entityManager->persist(new TeamMember($team, $player));
            }

            ++$seed;
        }

        $entityManager->flush();
    }

    private function reachesTheTeamMatchesPhase(): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while (PhaseKind::TeamMatches !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }

        // Le tour est publié, ses paris pas encore ouverts : c'est le geste à
        // l'essai (#294).
        self::publishTeamRounds($event);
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

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
        $this->phones['Olive'] = $this->client->getCookieJar()->all();
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }

    /** Reprendre le téléphone de ce joueur : ses cookies, et rien d'autre. */
    private function as(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }
    }

    private function openBets(): void
    {
        $this->client->request('POST', $this->sheet().'/open-bets', ['_csrf_token' => $this->token()]);
    }

    private function wall(): Crawler
    {
        return $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::MASTER_TOKEN);
    }
}
