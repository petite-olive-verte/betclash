<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * La grille du tour côté joueur (MVP-17).
 *
 * Elle n'a pas d'artboard : les vingt écrans de `design/Écran Joueur.dc.html`
 * n'en contiennent aucun, et la seule grille du dépôt est celle de l'écran
 * maître, en 1920×1080. Ce qu'on vérifie ici est donc le contenu, pas la
 * forme : tous les duels, leur état, leur score, et le chemin vers le marché
 * quand il y en a un.
 */
final class PlayerRoundTest extends WebTestCase
{
    use ChoosesTheGameOfTheRound;

    private KernelBrowser $client;

    private string $code;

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Sans session, la grille renvoie vers l'entrée par code")]
    public function testWithoutASessionTheGridSendsBackToTheCodeEntry(): void
    {
        $this->client->request('GET', $this->url());

        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un code de partie inconnu rend la page « code inconnu »')]
    public function testAnUnknownJoinCodeRendersTheUnknownCodePage(): void
    {
        $this->client->request('GET', '/e/ZZZZZZ/round');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('La grille porte tous les duels du tour publié, byes compris')]
    public function testTheGridCarriesEveryDuelOfThePublishedRound(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'Alice');
        self::assertSelectorTextContains('#round-1', 'Bob');
        self::assertSelectorTextContains('#round-1', 'Chloé');
    }

    #[TestDox('Le jeu est nommé une fois, en tête du tour, et la carte porte le passage')]
    public function testTheGameIsNamedOnceAtTheHeadOfTheRoundAndTheCardCarriesThePosition(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $game = $this->gameNameOf($round);

        $crawler = $this->opens('Alice');

        // Le jeu du tour, une fois : le tour suivant en prendra un autre (#99).
        self::assertSelectorTextContains('#round-1 .grid-round__title', 'Tour 1 · '.$game);
        $card = $crawler->filter('#round-1 .grid-duel')->first();

        // La carte dit où le duel passe dans la file, et ne répète pas le jeu.
        self::assertStringContainsString('Passage 1', $card->text());
        self::assertStringNotContainsString($game, $card->text());
        self::assertSame(1, $round->getDuels()[0]->getPosition());
    }

    #[TestDox("Chaque ligne porte l'état de son duel")]
    public function testEachRowCarriesTheStateOfItsDuel(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'À venir');
        // L'exempt d'un effectif impair a sa ligne, sous le libellé que le
        // cycle de vie porte déjà.
        self::assertSelectorTextContains('#round-1', 'Exempt');
    }

    #[TestDox('Une ligne mène au marché de son duel')]
    public function testARowLeadsToTheMarketOfItsDuel(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        self::assertSelectorExists('a.grid-duel[href*="/market/"]');
    }

    #[TestDox("Un exempt n'a pas de marché, donc pas de lien mort")]
    public function testAByeHasNoMarketAndThereforeNoDeadLink(): void
    {
        $this->threePlayers();
        $this->publishARound();

        $this->opens('Alice');

        // Trois joueurs : un duel, qui a son marché, et un exempt qui n'en a
        // pas. Une seule ligne est donc cliquable sur les deux.
        self::assertSelectorCount(2, '.grid-duel');
        self::assertSelectorCount(1, 'a.grid-duel');
    }

    #[TestDox('Le score du duel en cours est lisible depuis la grille')]
    public function testTheScoreOfTheRunningDuelIsReadableFromTheGrid(): void
    {
        $this->threePlayers();
        $round = $this->publishARound();
        $duel = $this->playedDuelOf($round);

        self::getContainer()->get(RecordLeg::class)($duel, $duel->getParticipantA(), null);

        $this->opens('Alice');

        self::assertSelectorTextContains('#round-1', 'En cours');
        self::assertSelectorTextContains('#round-1 .grid-duel__score', '1');
    }

    #[TestDox('Deux tours qui se chevauchent restent séparés, le plus récent en tête')]
    public function testTwoOverlappingRoundsStaySeparateWithTheMostRecentFirst(): void
    {
        $this->threePlayers();
        $this->publishARound();
        $this->publishARound();

        $crawler = $this->opens('Alice');

        // Le tour du haut est le plus récent : c'est celui sur lequel on parie.
        // Chacun annonce son jeu, une fois, en tête de son bloc (#99).
        $titles = $crawler->filter('.grid-round__title')->each(static fn ($title): string => \trim($title->text()));

        self::assertCount(2, $titles);
        self::assertStringStartsWith('Tour 2 · ', $titles[0]);
        self::assertStringStartsWith('Tour 1 · ', $titles[1]);
        self::assertNotSame($titles[0], $titles[1]);
    }

    private function playedDuelOf(Round $round): Duel
    {
        foreach ($round->getDuels() as $duel) {
            if (!$duel->isBye()) {
                return $duel;
            }
        }

        self::fail('Le tour n\'a pas de duel joué.');
    }

    /** Le nom du jeu qu'un tour porte, tel que la salle le lit. */
    private function gameNameOf(Round $round): string
    {
        foreach (self::getContainer()->get(CatalogueReaderInterface::class)->forDuels($round->getEvent()) as $game) {
            if ($game->id->equals($round->getGameId())) {
                return $game->name;
            }
        }

        self::fail('Le jeu du tour a quitté le catalogue.');
    }

    private function publishARound(): Round
    {
        $event = $this->participant('Alice')->getEvent();

        return self::getContainer()->get(PublishRound::class)(
            $event,
            self::getContainer()->get(GenerateRound::class)($event, self::nextGameId($event)),
        );
    }

    private function threePlayers(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé');
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nicknameKey' => Nickname::fromString($nickname)->key]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function url(): string
    {
        return '/e/'.$this->code.'/round';
    }

    private function opens(string $nickname): Crawler
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function joins(string $nickname): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => 'player',
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
