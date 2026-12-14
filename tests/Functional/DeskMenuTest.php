<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\ChangePhase;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Tests\Support\Avatars;
use App\Tests\Support\PublishesTeamRounds;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le menu du desk (#124) : les sections, au même endroit et dans le même
 * ordre, sur chacune d'elles. La dixième, Classements, est venue avec #138.
 * Depuis #257, « Plus » ne montre que celles du moment : avant le lancement,
 * le samedi, le dimanche, puis la cérémonie qui s'ajoute au vote.
 *
 * Les libellés sont écrits en dur, dans l'ordre de la grille — le samedi, le
 * dimanche, ce qui sert toute la partie, puis ce qu'on y lit. Une section
 * ajoutée ou déplacée sans que la spec le dise fait rougir la suite.
 */
final class DeskMenuTest extends WebTestCase
{
    use PublishesTeamRounds;

    use StartsTheGame;

    private const string PASSWORD = 'change-moi';

    private const string MENU = 'nav[aria-label="Les sections de l\'espace commissaire"]';

    private KernelBrowser $client;

    private string $code;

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

        // Seul le limiteur de l'entrée par code se remet à zéro : il est clé par
        // IP, donc partagé par toute la suite.
        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du commissaire.
        $this->joins('Olive');
    }

    /** @return iterable<string, array{string, string}> */
    public static function sections(): iterable
    {
        yield 'Les tours' => ['/desk', 'Les tours'];
        yield 'Les duels' => ['/desk/scoring', 'Les duels'];
        yield 'Litiges' => ['/desk/disputes', 'Litiges'];
        yield 'Les équipes' => ['/desk/teams', 'Les équipes'];
        yield 'Les matchs' => ['/desk/matches', 'Les matchs'];
        yield 'Cérémonie' => ['/desk/ceremony', 'Cérémonie'];
        yield "L'écran" => ['/desk/screen', "L'écran"];
        yield 'Direction' => ['/desk/direction', 'Direction'];
        yield 'Les jeux' => ['/desk/games', 'Les jeux'];
        yield 'Classements' => ['/desk/rankings', 'Classements'];
    }

    #[TestDox('Avant le lancement, « Plus » ne montre que l\'écran, la direction et les jeux')]
    public function testBeforeTheLaunchTheMenuShowsTheScreenTheDirectionAndTheGames(): void
    {
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        self::assertResponseIsSuccessful();
        self::assertSame(["L'écran", 'Direction', 'Les jeux'], $this->labels($crawler));
    }

    #[TestDox('Le samedi, « Plus » laisse les équipes et les matchs de côté')]
    public function testOnSaturdayTheMenuLeavesTheTeamsAndTheMatchesAside(): void
    {
        self::startTheGameOf($this->code);
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Les tours', 'Les duels', 'Litiges', "L'écran", 'Direction', 'Les jeux', 'Classements'],
            $this->labels($crawler),
        );
    }

    #[TestDox('Le dimanche, « Plus » laisse les duels et les litiges de côté')]
    public function testOnSundayTheMenuLeavesTheDuelsAndTheDisputesAside(): void
    {
        $this->reaches(PhaseKind::TeamMatches);
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Les tours', 'Les équipes', 'Les matchs', "L'écran", 'Direction', 'Les jeux', 'Classements'],
            $this->labels($crawler),
        );
    }

    #[TestDox('Au vote, la cérémonie s\'ajoute au dimanche, et la saisie reste celle des matchs')]
    public function testAtTheVoteTheCeremonyJoinsSundayAndTheScoringTabStaysOnTheMatches(): void
    {
        $this->reaches(PhaseKind::Vote);
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/direction');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Les tours', 'Les équipes', 'Les matchs', 'Cérémonie', "L'écran", 'Direction', 'Les jeux', 'Classements'],
            $this->labels($crawler),
        );
        self::assertSame(
            '/e/'.$this->code.'/desk/matches',
            $crawler->filter('.desk-bar > a.desk-bar__tab')->eq(1)->attr('href'),
        );
    }

    #[TestDox('Une section que le moment masque reste dans « Plus » quand on s\'y trouve')]
    public function testASectionTheMomentHidesStaysInTheMenuWhileYouAreOnIt(): void
    {
        self::startTheGameOf($this->code);
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk/teams');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Les tours', 'Les duels', 'Litiges', 'Les équipes', "L'écran", 'Direction', 'Les jeux', 'Classements'],
            $this->labels($crawler),
        );
        self::assertSelectorExists('.desk-menu > summary.desk-bar__tab--current');
        self::assertSelectorTextContains('.desk-nav__tile[aria-current="page"]', 'Les équipes');
    }

    #[TestDox('Le dimanche, « Les tours » des équipes ramène aussi à la partie depuis son en-tête')]
    public function testOnSundayTheTeamRoundsLeadBackToTheGameFromTheirHeader(): void
    {
        $this->reaches(PhaseKind::TeamMatches);
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.desk-head a[href="/e/'.$this->code.'"]');
    }

    #[DataProvider('sections')]
    #[TestDox('$label se repère elle-même, et elle seule')]
    public function testEverySectionMarksItselfAsTheCurrentOne(string $path, string $label): void
    {
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.$path);

        self::assertResponseIsSuccessful();

        $current = $crawler->filter(self::MENU.' a[aria-current="page"] .desk-nav__label')->each(
            static fn (Crawler $tile): string => \trim($tile->text('')),
        );

        self::assertSame([$label], $current);
    }

    #[DataProvider('sections')]
    #[TestDox('$label a pour titre le nom lu sur sa tuile')]
    public function testEverySectionIsTitledAfterItsTile(string $path, string $label): void
    {
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.$path);

        self::assertResponseIsSuccessful();
        self::assertSame($label, \trim($crawler->filter('h1')->text('')));
        self::assertStringStartsWith($label.' — ', \trim($crawler->filter('title')->text('')));
    }

    #[TestDox("Les écrans de geste d'un duel n'ont pas de menu")]
    public function testTheGestureScreensOfADuelCarryNoMenu(): void
    {
        self::startTheGameOf($this->code);
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');
        $this->assertNoMenu($this->client->followRedirect(), "l'aperçu du tour");

        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();

        $list = $this->client->request('GET', '/e/'.$this->code.'/desk/scoring');
        $sheet = $list->filter('.row--tap')->first()->link()->getUri();

        $this->assertGestureScreensCarryNoMenu($sheet, 'du duel');
    }

    #[TestDox("Les écrans de geste d'un match n'ont pas de menu")]
    public function testTheGestureScreensOfAMatchCarryNoMenu(): void
    {
        $this->composes(['Alice', 'Bob'], ['Chloé', 'Olive']);
        $this->reachesTheTeamMatchesPhase();
        $this->takesTheDesk();

        $list = $this->client->request('GET', '/e/'.$this->code.'/desk/matches');
        $sheet = $list->filter('.row--tap')->first()->link()->getUri();

        // La saisie vient après le moment des paris et le lancement (#294).
        $this->assertNoMenu($this->client->request('GET', $sheet), 'la feuille du match avant son lancement');
        $this->client->submitForm('Ouvrir les paris au mur');
        $this->client->request('GET', $sheet);
        $this->client->submitForm('Fermer les paris et lancer le match');

        $this->assertGestureScreensCarryNoMenu($sheet, 'du match');
    }

    /**
     * La feuille, la confirmation et le conflit, dans l'ordre où un greffier
     * les rencontre : une manche saisie, la suivante qui déciderait, puis un
     * appui parti d'un écran resté sur la première version.
     */
    private function assertGestureScreensCarryNoMenu(string $sheet, string $ofWhat): void
    {
        $crawler = $this->client->request('GET', $sheet);
        self::assertResponseIsSuccessful();
        $this->assertNoMenu($crawler, 'la feuille '.$ofWhat);

        $leader = \trim($crawler->filter('.tally__name--a')->text(''));
        $stale = (string) $crawler->filter('input[name="_csrf_token"]')->first()->attr('value');
        $other = (string) $crawler->filter('input[name="winner"]')->last()->attr('value');

        // Le duel se gagne en 3 manches, le match d'équipe en 2 (#134) : on
        // frappe jusqu'à ce que la suivante devienne décisive, plutôt que de
        // compter les manches d'un format qu'on ne connaît pas ici. La
        // décisive est un lien, les autres des boutons de formulaire.
        for ($leg = 0; 0 === $crawler->filter('a.tap')->count(); ++$leg) {
            self::assertLessThan(10, $leg, 'La manche décisive ne vient jamais.');

            $this->client->submitForm('Manche pour '.$leader);
            $crawler = $this->client->request('GET', $sheet);
        }

        $crawler = $this->client->clickLink('Manche pour '.$leader);
        self::assertResponseIsSuccessful();
        $this->assertNoMenu($crawler, 'la confirmation '.$ofWhat);

        $crawler = $this->client->request('POST', $sheet.'/leg', [
            '_csrf_token' => $stale,
            'winner' => $other,
            'version' => 1,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertNoMenu($crawler, 'le conflit '.$ofWhat);
    }

    private function assertNoMenu(Crawler $crawler, string $where): void
    {
        self::assertCount(0, $crawler->filter(self::MENU), $where.' porte le menu');
    }

    /** @return list<string> */
    private function labels(Crawler $crawler): array
    {
        return $crawler->filter(self::MENU.' a .desk-nav__label')->each(
            static fn (Crawler $label): string => \trim($label->text('')),
        );
    }

    /**
     * Les équipes, posées comme le commissaire les saisirait au desk.
     *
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

    /** Le programme jusqu'au dimanche matin : c'est l'activation qui génère. */
    private function reachesTheTeamMatchesPhase(): void
    {
        $this->reaches(PhaseKind::TeamMatches);

        // Le dimanche ne pose plus rien à l'activation : les matchs naissent à
        // la publication d'un tour d'équipes (#148).
        self::publishTeamRounds($this->event());
    }

    /** Le programme déroulé jusqu'à cette phase, comme Direction le ferait. */
    private function reaches(PhaseKind $kind): void
    {
        $event = $this->event();
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($event);

        while ($kind !== $event->getActivePhase()?->getKind()) {
            $phases->next($event);
        }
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
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
