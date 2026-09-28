<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueReaderInterface;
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
 * Le desk du commissaire, côté écran (MVP-13, MVP-13b, MVP-13c, artboard
 * « Desk · Générer le tour ») : choisir le jeu du round-robin, le continuer
 * tour par tour, relire, publier — et rien de tout cela sans le mot de passe
 * du desk.
 *
 * Les règles du round-robin ont leurs tests ailleurs (`PlayerRoundRobinTest`,
 * `RoundTest`) : ici, ce sont les gestes de l'écran qu'on regarde, et les deux
 * régimes du formulaire — choisir un jeu, ou continuer celui qui est en cours
 * (#123).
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

    #[TestDox('Le round-robin en cours se continue sans rechoisir le jeu')]
    public function testTheCurrentRoundRobinContinuesWithoutChoosingTheGameAgain(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // Régime de continuation : il n'y a pas de jeu à choisir, et l'écran dit
        // où en est le round-robin — « tour 2 sur 3 » (#123).
        self::assertSelectorNotExists('select[name="game"]');
        self::assertSelectorTextContains('.header__meta', $this->playedGameName().' : tour 2 sur 3');
        self::assertSelectorTextContains('.card__note', 'Encore 2 tours avant de changer de jeu');
        self::assertSelectorExists('button:contains("Générer le tour 2")');
    }

    #[TestDox('Le dernier tour du round-robin se dit comme tel')]
    public function testTheLastRoundOfTheRoundRobinSaysSo(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);
        $this->publishes(2);

        self::assertSelectorTextContains('.header__meta', 'tour 3 sur 3');
        self::assertSelectorTextContains('.card__note', 'Le dernier : le jeu suivant s\'ouvre après lui.');
    }

    #[TestDox('Le round-robin terminé, le formulaire ne propose que les jeux pas encore joués')]
    public function testOnceTheRoundRobinIsOverTheFormOnlyOffersTheGamesNotPlayedYet(): void
    {
        $this->takesTheDesk();
        $this->playsTheWholeRoundRobin();

        $options = $this->client->getCrawler()->filter('select[name="game"] option');

        // Quatre joueurs, trois tours sur le jeu : le catalogue perd un jeu, pas
        // un tour (#123).
        self::assertCount(7, $options);
        self::assertNotContains($this->playedGameName(), $options->each(
            static fn (Crawler $option): string => $option->text(),
        ));
        self::assertSelectorTextContains('.header__meta', '3 tours publiés · 7 jeux à jouer');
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

    #[TestDox("Un autre jeu est refusé tant que le round-robin n'est pas publié, en 422")]
    public function testAnotherGameIsRefusedUntilTheRoundRobinIsPublished(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // Le deuxième onglet du desk, resté sur l'ancienne liste : il annonce un
        // autre jeu alors que le round-robin courant n'est pas allé au bout.
        $this->posts($this->unplayedGameId());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'n\'est pas terminé');
        self::assertCount(1, $this->rounds());
    }

    #[TestDox("Le round-robin fini, générer sans nommer de jeu est refusé plutôt que d'en consommer un")]
    public function testOnceTheRoundRobinIsOverGeneratingWithoutNamingAGameIsRefused(): void
    {
        $this->takesTheDesk();
        $this->publishes(1);

        // Un onglet resté sur le formulaire de continuation, qui n'a pas de
        // sélecteur de jeu ; pendant ce temps le premier onglet finit le
        // round-robin. Le geste rejoué ne doit pas ouvrir un jeu que personne
        // n'a nommé : un tour publié le consomme définitivement (ADR-018).
        $token = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value') ?? '';

        $this->publishes(2);
        $this->publishes(3);

        $this->client->request('POST', '/e/'.$this->code.'/desk/round', ['_csrf_token' => $token]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'choisis le jeu du tour suivant');
        self::assertCount(3, $this->rounds());
    }

    #[TestDox('Un jeu déjà joué est refusé avec son motif, en 422')]
    public function testAGameAlreadyPlayedIsRefusedWithItsReason(): void
    {
        $this->takesTheDesk();
        $this->playsTheWholeRoundRobin();

        // Le round-robin est allé au bout, le desk a de nouveau la main sur le
        // catalogue — mais pas sur un jeu déjà consommé.
        $this->posts($this->playedGameId());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'a déjà été joué');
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

    /**
     * Le round-robin du premier jeu, publié jusqu'au bout : quatre joueurs, donc
     * trois tours. C'est là, et pas avant, que le desk retrouve le catalogue.
     */
    private function playsTheWholeRoundRobin(): void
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
        $this->client->submitForm('Prendre le desk', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
    }

    private function joins(string $nickname): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => 'player',
        ]);
        $this->client->followRedirect();
    }
}
