<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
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

    private Uuid $event;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->event = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("L'écran maître n'ouvre pas sans jeton")]
    public function testTheMasterScreenDoesNotOpenWithoutAToken(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[TestDox("Un mauvais jeton n'ouvre rien")]
    public function testAWrongTokenOpensNothing(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/master?t=au-hasard');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[TestDox("L'écran maître affiche le code et son QR")]
    public function testTheMasterScreenShowsTheCodeAndItsQr(): void
    {
        $crawler = $this->client->request('GET', $this->master());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.invitation__code', $this->code);
        self::assertSelectorTextContains('.invitation__url', '/j/'.$this->code);
        self::assertCount(1, $crawler->filter('.invitation__qr svg'));
    }

    #[TestDox("Un lobby vide le dit et n'affiche aucune tuile")]
    public function testAnEmptyLobbySaysSoAndShowsNoTile(): void
    {
        $crawler = $this->client->request('GET', $this->master());

        self::assertSelectorExists('#lobby-empty');
        self::assertCount(0, $crawler->filter('#lobby-grid .tile'));
        self::assertSelectorTextContains('.lobby-count', '0');
    }

    #[TestDox('La grille du maître porte les participants déjà entrés')]
    public function testTheMasterGridCarriesParticipantsAlreadyIn(): void
    {
        $this->joins('Bob');
        $this->client->getCookieJar()->clear();
        $this->joins('Alice');

        $crawler = $this->client->request('GET', $this->master());

        self::assertCount(2, $crawler->filter('#lobby-grid .tile'));
        self::assertSelectorTextContains('#lobby-grid', 'Bob');
        self::assertSelectorTextContains('#lobby-grid', 'Alice');
        self::assertSelectorTextContains('.lobby-count', '2');
        self::assertSelectorNotExists('#lobby-empty');
    }

    #[TestDox("L'écran maître n'écoute que les canaux publics")]
    public function testTheMasterScreenOnlyListensToPublicChannels(): void
    {
        $crawler = $this->client->request('GET', $this->master());

        $source = $crawler->filter('[data-controller~="symfony--ux-turbo--mercure-turbo-stream"]');
        self::assertCount(1, $source);

        $listened = \json_decode(
            (string) $source->attr('data-symfony--ux-turbo--mercure-turbo-stream-topics-value'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertSame(Topic::publicSelectors($this->event), $listened);
    }

    #[TestDox('Une arrivée pousse sa tuile, sa ligne et le compteur')]
    public function testAnArrivalPushesItsTileItsRowAndTheCounter(): void
    {
        $this->joins('Bob');

        $published = SpyHub::on(Topic::lobby($this->event));
        self::assertCount(1, $published);

        $stream = $published[0]->getData();
        self::assertFalse($published[0]->isPrivate());
        self::assertStringContainsString('<turbo-stream action="append" target="lobby-grid">', $stream);
        self::assertStringContainsString('<turbo-stream action="append" target="lobby-list">', $stream);
        self::assertStringContainsString('<turbo-stream action="update" targets=".lobby-count">', $stream);
        self::assertStringContainsString('<turbo-stream action="remove" target="lobby-empty">', $stream);
        self::assertStringContainsString('Bob', $stream);
    }

    #[TestDox("L'écran joueur annonce l'entrée et la cagnotte de départ")]
    public function testThePlayerScreenAnnouncesTheEntryAndTheStartingWallet(): void
    {
        $this->joins('Bob');

        self::assertSelectorTextContains('.identity__nickname', 'Bob');
        self::assertSelectorTextContains('.wallet', '100');
        self::assertSelectorTextContains('.schedule', 'Samedi — duels');
    }

    #[TestDox('Le programme nomme ses phases sans leur donner d\'heure')]
    public function testTheScheduleNamesItsPhasesWithoutATime(): void
    {
        $this->joins('Bob');

        // « Dimanche soir — vote du meilleur jeu » est prévue à 17 h dans
        // l'édition : l'heure est bien là, et l'écran ne la dit pas.
        self::assertSelectorTextContains('.schedule', 'Dimanche soir — vote du meilleur jeu');
        self::assertDoesNotMatchRegularExpression(
            '/\d{1,2}\s?h\s?\d{2}/',
            $this->client->getCrawler()->filter('.schedule')->text(''),
        );
    }

    #[TestDox("L'écran joueur liste les autres sans se compter deux fois")]
    public function testThePlayerScreenListsTheOthersWithoutCountingItselfTwice(): void
    {
        $this->joins('Bob');
        $this->client->getCookieJar()->clear();
        $this->joins('Alice');

        $crawler = $this->client->getCrawler();

        self::assertCount(1, $crawler->filter('#lobby-list .row'));
        self::assertSelectorTextContains('#lobby-list', 'Bob');
        self::assertSelectorTextContains('.lobby-count', '2');
    }

    private function master(): string
    {
        return '/e/'.$this->code.'/master?t='.self::JETON;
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

        self::assertResponseIsSuccessful();
    }
}
