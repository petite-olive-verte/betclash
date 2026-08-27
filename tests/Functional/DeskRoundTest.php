<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Repository\MarketRepository;
use App\Module\Duels\Entity\Round;
use App\Module\Duels\Repository\RoundRepository;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le desk du commissaire, côté écran (MVP-13, artboard « Desk · Générer le
 * tour ») : générer, relire, publier — et rien de tout cela sans le mot de
 * passe du desk.
 *
 * Les règles de l'appariement ont leurs tests ailleurs (`SwissPairingTest`,
 * `RoundTest`) : ici, ce sont les gestes de l'écran qu'on regarde.
 */
final class DeskRoundTest extends WebTestCase
{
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
        self::assertSelectorTextContains('.header__meta', '0 sur 5 publiés');
        self::assertSelectorTextContains('.list__empty', 'Aucun tour publié');
        self::assertSelectorExists('button:contains("Générer le tour 1")');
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
        // Quatre joueurs, deux duels, chacun avec son jeu et son terrain.
        self::assertCount(2, $crawler->filter('.row--duel'));
        self::assertStringContainsString('Terrain', $crawler->filter('.row__role--under')->text());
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

        self::assertSelectorTextContains('.header__meta', '1 sur 5 publiés');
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

    #[TestDox('Le desk dit pourquoi il ne peut pas apparier')]
    public function testTheDeskSaysWhyItCannotPair(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement("UPDATE game_game SET status = 'retired'");
        $entityManager->clear();

        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk');
        $this->client->submitForm('Générer le tour 1');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'Aucun jeu de duel');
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
