<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\DuelRepository;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\Avatars;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Le desk du commissaire, côté écran (MVP-13, MVP-13b, MVP-13d, artboard
 * « Desk · Générer le tour ») : choisir le jeu du tour, relire, publier — et
 * rien de tout cela sans le mot de passe du desk.
 *
 * Les règles de la rotation ont leurs tests ailleurs (`PlayerRoundRobinTest`,
 * `RoundTest`) : ici, ce sont les gestes de l'écran qu'on regarde. Le
 * formulaire n'a plus qu'un état depuis qu'un jeu donne un seul tour — le choix
 * du jeu parmi ceux qui restent (#133).
 */
final class DeskRoundTest extends WebTestCase
{
    use ChoosesTheGameOfTheRound;

    use StartsTheGame;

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

        foreach (['Alice', 'Bob', 'Chloé'] as $nickname) {
            $this->joins($nickname);
            $this->client->getCookieJar()->clear();
        }

        // Le téléphone qui reste en main est celui du commissaire.
        $this->joins('David');

        // La salle est au complet : le commissaire lance la partie, sans quoi
        // aucun tour ne se génère (MVP-19b, #96). Ce que le desk montre avant
        // le lancement, c'est `BeforeTheStartTest` qui le regarde.
        self::startTheGameOf($this->code);
    }

    #[TestDox("Un téléphone qui n'est pas de la partie est renvoyé à l'entrée")]
    public function testAPhoneThatIsNotInTheGameIsSentBackToTheDoor(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un joueur sans le mot de passe est renvoyé au mot de passe')]
    public function testAPlayerWithoutThePasswordIsSentBackToThePassword(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseRedirects('/e/'.$this->code.'/staff');
    }

    #[TestDox('Les tours ont deux onglets ; le samedi, « Duel 1v1 » s\'ouvre d\'abord')]
    public function testTheRoundsHaveTwoTabsAndOnSaturdayTheOneVersusOneTabOpensFirst(): void
    {
        $this->takesTheDesk();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSame(['Duel 1v1', 'Duel équipes'], $crawler->filter('nav.tabs .tab')->each(
            static fn (Crawler $tab): string => \trim($tab->text()),
        ));
        self::assertSelectorTextContains('.tab--on', 'Duel 1v1');
        self::assertSelectorExists('button:contains("Générer le tour 1")');
    }

    #[TestDox('Le samedi, l\'onglet « Duel équipes » s\'ouvre et dit ce qui manque, sans rien proposer')]
    public function testOnSaturdayTheTeamTabOpensAndSaysWhatIsMissing(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk?part=team');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.tab--on', 'Duel équipes');
        self::assertSelectorNotExists('button:contains("Générer le tour")');
        self::assertSelectorTextContains('.card__note', 'La phase « Équipes — draft et matchs » n\'est pas ouverte');
    }

    #[TestDox('Un tour publié porte son état avec son glyphe, et la file vide le dit')]
    public function testAPublishedRoundCarriesItsStateWithItsGlyph(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        self::assertSelectorTextContains('.list__empty', 'Aucun tour publié');

        $this->client->submitForm('Générer le tour 1');
        $this->client->followRedirect();
        self::assertSelectorExists('button:contains("Publier le tour 1")');

        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.row__role', 'Publié');
    }

    #[TestDox('Le desk annonce ce qui reste à publier')]
    public function testTheDeskAnnouncesWhatIsLeftToPublish(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__meta', '0 tour publié · 8 jeux à jouer');
        self::assertSelectorTextContains('.list__empty', 'Aucun tour publié');
        self::assertSelectorExists('button:contains("Générer le tour 1")');
    }

    #[TestDox('Un tour publié consomme son jeu, et le suivant se choisit dans ce qui reste')]
    public function testAPublishedRoundConsumesItsGameAndTheNextIsChosenFromWhatIsLeft(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // Un jeu, un tour (#133) : le formulaire propose toujours un jeu, et
        // celui qu'on vient de jouer n'y est plus.
        $options = $this->client->getCrawler()->filter('.picks .pick__name');

        self::assertCount(7, $options);
        self::assertNotContains($this->playedGameName(), $options->each(
            static fn (Crawler $option): string => $option->text(),
        ));
        self::assertSelectorTextContains('.header__meta', '1 tour publié · 7 jeux à jouer');
        self::assertSelectorExists('button:contains("Générer le tour 2")');
    }

    #[TestDox("Ni la liste des tours ni l'aperçu n'écrivent « tour k sur K »")]
    public function testNeitherTheRoundListNorThePreviewWritesRoundKOutOfK(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // La liste dit ce qui reste, et rien d'autre : le bloc de continuation
        // et sa phrase « Encore n tours avant de changer de jeu » sont partis
        // avec les tours multiples d'un jeu (#133).
        self::assertSame(
            '1 tour publié · 7 jeux à jouer',
            \trim($this->client->getCrawler()->filter('.header__meta')->text()),
        );
        self::assertSelectorExists('input[name="game"]');

        // Et l'aperçu non plus ne porte de rang : c'est là que « tour 2 sur 3 »
        // se lisait en premier.
        $this->client->submitForm('Générer le tour 2');
        $this->client->followRedirect();

        self::assertDoesNotMatchRegularExpression(
            '/tour\s+\d+\s+sur\s+\d+/i',
            $this->client->getCrawler()->filter('body')->text(),
        );
    }

    #[TestDox("Générer mène à l'aperçu, sans rien publier")]
    public function testGeneratingLeadsToThePreviewWithoutPublishingAnything(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');

        self::assertResponseRedirects('/e/'.$this->code.'/desk/round/preview');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.header__title', 'Tour 1 — aperçu');
        // Le jeu du tour est annoncé une fois, en tête.
        self::assertSelectorTextContains('.header__meta', $this->firstGameName());
        // Quatre joueurs, deux duels, qui passent l'un après l'autre.
        self::assertCount(2, $crawler->filter('.row--duel'));
        self::assertStringContainsString('Passage 1', $crawler->filter('.row__role--under')->text());
        self::assertSame([], $this->rounds());
    }

    #[TestDox("L'aperçu nomme le joueur qui tiendra le joker, et le nom tient jusqu'à la publication")]
    public function testThePreviewNamesTheJokerHolderAndTheNameHoldsUntilPublication(): void
    {
        $this->anOddField();
        $this->takesTheDesk();
        $this->generates();

        // Récit 1 : le commissaire lit le nom avant d'annoncer à la salle. Cinq
        // joueurs, donc trois duels, dont un porte la mention.
        $crawler = $this->client->getCrawler();

        self::assertCount(3, $crawler->filter('.row--duel'));

        $named = $crawler->filter('.row__nickname')->reduce(
            static fn (Crawler $row): bool => \str_contains($row->text(), '(joker)'),
        );

        self::assertCount(1, $named, "L'aperçu ne nomme pas celui qui tiendra le joker.");

        $announced = \trim($named->text());

        // Récit 7 : recharger la page ne redistribue rien — c'est le même nom
        // que le commissaire vient d'annoncer.
        $this->client->request('GET', '/e/'.$this->code.'/desk/round/preview');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($announced, $this->client->getCrawler()->filter('.list')->text());

        // Et la publication recopie ce nom, elle ne retire pas.
        $this->client->submitForm('Publier le tour 1');
        $this->client->followRedirect();

        $holder = $this->jokerHolderInBase();

        self::assertStringContainsString($holder, $announced, 'Le joker publié n\'est pas celui que l\'aperçu annonçait.');
    }

    #[TestDox("L'aperçu déclare le joueur qui reprend le joker, plutôt que de le taire")]
    public function testThePreviewDeclaresThePlayerTakingTheJokerAgain(): void
    {
        // Trois joueurs : à chaque tour l'un est seul et ne peut pas tenir son
        // propre joker, donc il ne reste que deux candidats. Les deux premiers
        // tours les servent chacun une fois ; au troisième, la reprise est
        // inévitable — et elle se **déclare** (récit 8, #135).
        $this->withdraws('Alice');
        $this->takesTheDesk();

        $this->publishes(1);
        $this->publishes(2);

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 3');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        // Deux relaxations ce tour-là, et l'aperçu les dit toutes les deux :
        // la paire qui revient — un duel joker est une rencontre — et le joker
        // repris. On lit l'ensemble, pas seulement la première ligne.
        $notices = $this->client->getCrawler()->filter('.notice')->each(
            static fn (Crawler $notice): string => $notice->text(),
        );

        self::assertNotEmpty(\array_filter(
            $notices,
            static fn (string $notice): bool => \str_contains($notice, 'reprend le joker'),
        ), 'L\'aperçu tait la reprise du joker : '.\implode(' | ', $notices));
    }

    #[TestDox("L'aperçu survit à un aller-retour par la liste des tours")]
    public function testThePreviewSurvivesARoundTripThroughTheRoundList(): void
    {
        $this->takesTheDesk();
        $this->generates();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        // Tant qu'un aperçu attend, on ne propose pas d'en composer un autre.
        self::assertSelectorTextContains('.button', "Reprendre l'aperçu du tour 1");
        self::assertSelectorNotExists('button:contains("Générer le tour")');
    }

    #[TestDox('Publier pose le tour et ouvre les marchés')]
    public function testPublishingLaysDownTheRoundAndOpensTheMarkets(): void
    {
        $this->takesTheDesk();
        $this->generates();

        $this->client->submitForm('Publier le tour 1');

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.header__meta', '1 tour publié · 7 jeux à jouer');
        self::assertSelectorTextContains('.row', 'Tour 1');
        self::assertSelectorTextContains('.row__role', '2 duels · Publié');
        self::assertCount(1, $this->rounds());
        self::assertCount(2, self::getContainer()->get(MarketRepository::class)->findAll());

        // L'aperçu consommé, le desk propose le tour suivant.
        self::assertSelectorTextContains('button', 'Générer le tour 2');
    }

    #[TestDox('Un aperçu publié ne se republie pas au rechargement')]
    public function testAPublishedPreviewIsNotRepublishedOnReload(): void
    {
        $this->takesTheDesk();
        $this->generates();
        $this->client->submitForm('Publier le tour 1');

        // Le geste rejoué à la main, aperçu déjà consommé : il n'a plus de
        // sujet et ramène simplement à la liste.
        $this->client->request('POST', '/e/'.$this->code.'/desk/round/publish', [
            '_csrf_token' => 'peu importe',
        ]);

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
        self::assertCount(1, $this->rounds());
    }

    #[TestDox('Un formulaire sans jeton valide ne génère rien')]
    public function testAFormWithoutAValidTokenGeneratesNothing(): void
    {
        $this->takesTheDesk();

        $this->client->request('POST', '/e/'.$this->code.'/desk/round', ['_csrf_token' => 'au-hasard']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'expiré');
        self::assertSame([], $this->rounds());
    }

    #[TestDox("Un aperçu qu'on n'a pas composé ramène à la liste")]
    public function testAPreviewThatWasNeverComposedLeadsBackToTheList(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk/round/preview');

        self::assertResponseRedirects('/e/'.$this->code.'/desk');
    }

    #[TestDox('Sans jeu au catalogue, le desk ne propose pas de générer')]
    public function testWithoutAGameInTheCatalogueTheDeskOffersNoGeneration(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement("UPDATE game_game SET status = 'retired'");
        $entityManager->clear();

        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Générer le tour")');
        // La phrase est celle du refus, pas une seconde écrite pour l'écran.
        self::assertSelectorTextContains('.card__note', 'Aucun jeu de duel n\'est retenu au catalogue');
    }

    #[TestDox('Un autre jeu est le tour suivant, plus un refus')]
    public function testAnotherGameIsSimplyTheNextRound(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // Le deuxième onglet du desk annonce un autre jeu : c'est exactement ce
        // qu'on attend de lui maintenant qu'un jeu donne un tour (#133).
        $this->posts($this->unplayedGameId());

        self::assertResponseRedirects('/e/'.$this->code.'/desk/round/preview');

        $this->client->followRedirect();

        self::assertSelectorTextContains('.header__title', 'Tour 2 — aperçu');
    }

    #[TestDox("Un formulaire sans jeu prend le premier de la liste plutôt que d'échouer")]
    public function testAFormWithoutAGameTakesTheFirstOneLeft(): void
    {
        $this->takesTheDesk();
        $this->client->request('GET', '/e/'.$this->code.'/desk');

        $expected = $this->firstGameName();

        $this->posts('');

        self::assertResponseRedirects('/e/'.$this->code.'/desk/round/preview');

        $this->client->followRedirect();

        self::assertSelectorTextContains('.header__meta', $expected);
    }

    #[TestDox('Un jeu déjà joué est refusé avec son motif, en 422')]
    public function testAGameAlreadyPlayedIsRefusedWithItsReason(): void
    {
        $this->takesTheDesk();
        $this->playsThreeRounds();

        // Trois jeux consommés : le desk garde la main sur le catalogue, mais
        // pas sur un jeu qu'un tour porte déjà.
        $this->posts($this->playedGameId());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Ce jeu a déjà été joué');
        self::assertCount(3, $this->rounds());
    }

    #[TestDox("Un jeu qui n'est plus jouable est refusé avec son motif")]
    public function testAGameThatIsNoLongerPlayableIsRefusedWithItsReason(): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->posts(Uuid::v7()->toRfc4122());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'plus au catalogue');
        self::assertSame([], $this->rounds());
    }

    /**
     * @return list<Round>
     */
    private function rounds(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return self::getContainer()->get(RoundRepository::class)->findBy([]);
    }

    /**
     * Un cinquième joueur, promu comme le commissaire le ferait : l'effectif
     * devient impair, donc le tour porte un duel joker (#135). Le décor en
     * compte quatre, et quatre joueurs n'en laissent aucun seul.
     */
    private function anOddField(): void
    {
        $this->client->getCookieJar()->clear();
        $this->joins('Émile');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $emile = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => 'Émile']);
        self::assertInstanceOf(Participant::class, $emile);
        $emile->setRole(ParticipantRole::Player);
        $entityManager->flush();
    }

    /** Le pseudo de celui qui tient le joker du tour publié. */
    private function jokerHolderInBase(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        foreach (self::getContainer()->get(DuelRepository::class)->findAll() as $duel) {
            $holder = $duel->getJoker();

            if ($holder instanceof Participant) {
                return $holder->getNickname();
            }
        }

        self::fail('Le tour publié n\'a pas de duel joker.');
    }

    /** Un forfait posé comme le commissaire le ferait, pour changer l'effectif. */
    private function withdraws(string $nickname): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = self::getContainer()->get(ParticipantRepository::class)->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);
        $participant->withdraw();
        $entityManager->flush();
    }

    private function generates(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');
        $this->client->followRedirect();
    }

    /** Un tour composé puis publié, et l'écran des tours relu derrière. */
    private function publishes(int $number): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour '.$number);
        $this->client->followRedirect();
        $this->client->submitForm('Publier le tour '.$number);
        $this->client->followRedirect();
    }

    /** Trois tours publiés, donc trois jeux consommés (#133). */
    private function playsThreeRounds(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->publishes($number);
        }
    }

    /** Le formulaire du desk, reposté depuis l'écran courant avec son jeton. */
    private function posts(string $gameId): void
    {
        $token = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value') ?? '';

        $this->client->request('POST', '/e/'.$this->code.'/desk/round', [
            '_csrf_token' => $token,
            'game' => $gameId,
        ]);
    }

    /** Un jeu du catalogue qu'aucun tour ne porte encore. */
    private function unplayedGameId(): string
    {
        $games = self::unplayedGames($this->event());

        self::assertNotSame([], $games, 'Plus aucun jeu à jouer.');

        return $games[0]->id->toRfc4122();
    }

    /** Le premier jeu de la liste : celui que le formulaire propose par défaut. */
    private function firstGameName(): string
    {
        return self::nextGame($this->event())->name;
    }

    /** Le jeu du tour 1, celui que le formulaire ne proposera plus. */
    private function playedGameName(): string
    {
        foreach (self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($this->event()) as $game) {
            if ($game->id->toRfc4122() === $this->playedGameId()) {
                return $game->name;
            }
        }

        self::fail('Le jeu du tour publié a quitté le catalogue.');
    }

    private function playedGameId(): string
    {
        $round = self::getContainer()->get(RoundRepository::class)->findOneBy([]);
        self::assertInstanceOf(Round::class, $round);

        return $round->getGameId()->toRfc4122();
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));
        self::assertInstanceOf(Event::class, $event);

        return $event;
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
