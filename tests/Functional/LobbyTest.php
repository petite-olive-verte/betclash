<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Shared\Realtime\Topic;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Le lobby des deux côtés : l'écran maître qui invite et se remplit, l'écran
 * joueur qui confirme l'entrée et montre la cagnotte
 * (doc/05-flow-invitation.md §4, artboards « Maître · Lobby » et
 * « Joueur · Lobby »).
 */
final class LobbyTest extends WebTestCase
{
    /** Le jeton de l'écran maître, tel que `.env.test` le pose. */
    private const string JETON = 'jeton-de-l-ecran-maitre';

    private KernelBrowser $client;

    private string $code;

    private Uuid $evenement;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::oublie();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->evenement = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    public function testLEcranMaitreNOuvrePasSansJeton(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testUnMauvaisJetonNOuvreRien(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master?t=au-hasard');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testLEcranMaitreAfficheLeCodeEtSonQr(): void
    {
        $crawler = $this->client->request('GET', $this->maitre());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.invitation__code', $this->code);
        self::assertSelectorTextContains('.invitation__url', '/j/'.$this->code);
        self::assertCount(1, $crawler->filter('.invitation__qr svg'));
    }

    public function testUnLobbyVideLeDitEtNAfficheAucuneTuile(): void
    {
        $crawler = $this->client->request('GET', $this->maitre());

        self::assertSelectorExists('#lobby-vide');
        self::assertCount(0, $crawler->filter('#lobby-grille .tuile'));
        self::assertSelectorTextContains('.lobby-compte', '0');
    }

    public function testLaGrilleDuMaitrePorteLesParticipantsDejaEntres(): void
    {
        $this->rejoint('Bob');
        $this->client->getCookieJar()->clear();
        $this->rejoint('Alice');

        $crawler = $this->client->request('GET', $this->maitre());

        self::assertCount(2, $crawler->filter('#lobby-grille .tuile'));
        self::assertSelectorTextContains('#lobby-grille', 'Bob');
        self::assertSelectorTextContains('#lobby-grille', 'Alice');
        self::assertSelectorTextContains('.lobby-compte', '2');
        self::assertSelectorNotExists('#lobby-vide');
    }

    public function testLEcranMaitreNEcouteQueLesCanauxPublics(): void
    {
        $crawler = $this->client->request('GET', $this->maitre());

        $source = $crawler->filter('[data-controller~="symfony--ux-turbo--mercure-turbo-stream"]');
        self::assertCount(1, $source);

        $ecoutes = \json_decode(
            (string) $source->attr('data-symfony--ux-turbo--mercure-turbo-stream-topics-value'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertSame(Topic::publicSelectors($this->evenement), $ecoutes);
    }

    public function testUneArriveePousseSaTuileSaLigneEtLeCompteur(): void
    {
        $this->rejoint('Bob');

        $publiees = SpyHub::sur(Topic::lobby($this->evenement));
        self::assertCount(1, $publiees);

        $stream = $publiees[0]->getData();
        self::assertFalse($publiees[0]->isPrivate());
        self::assertStringContainsString('<turbo-stream action="append" target="lobby-grille">', $stream);
        self::assertStringContainsString('<turbo-stream action="append" target="lobby-liste">', $stream);
        self::assertStringContainsString('<turbo-stream action="update" targets=".lobby-compte">', $stream);
        self::assertStringContainsString('<turbo-stream action="remove" target="lobby-vide">', $stream);
        self::assertStringContainsString('Bob', $stream);
    }

    public function testLEcranJoueurAnnonceLEntreeEtLaCagnotteDeDepart(): void
    {
        $this->rejoint('Bob');

        self::assertSelectorTextContains('.identite__pseudo', 'Bob');
        self::assertSelectorTextContains('.cagnotte', '100');
        self::assertSelectorTextContains('.programme', 'Samedi — duels');
    }

    public function testLEcranJoueurListeLesAutresSansSeCompterDeuxFois(): void
    {
        $this->rejoint('Bob');
        $this->client->getCookieJar()->clear();
        $this->rejoint('Alice');

        $crawler = $this->client->getCrawler();

        self::assertCount(1, $crawler->filter('#lobby-liste .ligne'));
        self::assertSelectorTextContains('#lobby-liste', 'Bob');
        self::assertSelectorTextContains('.lobby-compte', '2');
    }

    private function maitre(): string
    {
        return '/e/'.$this->code.'/master?t='.self::JETON;
    }

    private function rejoint(string $pseudo): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'pseudo' => $pseudo,
            'avatar' => 'renard',
            'role' => 'player',
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }
}
