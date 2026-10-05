<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Entity\Participant;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * L'abonnement temps réel d'un écran : le jeton que Symfony lui délivre, et ce
 * qu'il l'autorise à écouter (doc/07-temps-reel.md §4, doc/10-securite.md §1).
 */
final class RealtimeTest extends WebTestCase
{
    /**
     * Le hub parle le protocole 0.x : le jeton d'abonnement voyage dans ce
     * cookie, et les canaux permis sont listés sous la revendication `mercure`.
     */
    private const string COOKIE = 'mercureAuthorization';

    private KernelBrowser $client;

    private string $code;

    private Uuid $event;

    protected function setUp(): void
    {
        $this->client = self::createClient();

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

    #[TestDox("L'écran joueur repart avec son jeton d'abonnement")]
    public function testThePlayerScreenLeavesWithItsSubscriptionToken(): void
    {
        $this->joins('Bob');

        $cookie = $this->subscriptionCookie();
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        self::assertSame('/.well-known/mercure', $cookie->getPath());
    }

    #[TestDox('Le jeton ouvre les canaux de la partie et celui du joueur')]
    public function testTheTokenOpensTheGameChannelsAndThePlayersOwn(): void
    {
        $this->joins('Bob');

        $allowed = $this->allowedChannels();

        foreach (Topic::publicSelectors($this->event) as $channel) {
            self::assertContains($channel, $allowed);
        }

        self::assertContains(Topic::participant($this->event, $this->participant('Bob')->getId()), $allowed);
    }

    #[TestDox("Le jeton d'un joueur n'ouvre pas le canal d'un autre")]
    public function testAPlayersTokenDoesNotOpenAnotherPlayersChannel(): void
    {
        $this->joins('Bob');
        $this->client->getCookieJar()->clear();
        $this->joins('Alice');

        self::assertNotContains(
            Topic::participant($this->event, $this->participant('Bob')->getId()),
            $this->allowedChannels(),
        );
    }

    #[TestDox('Aucun jeton sans session dans la partie')]
    public function testNoTokenWithoutASessionInTheGame(): void
    {
        $this->client->request('GET', '/e/'.$this->code);

        $response = $this->client->getResponse();
        $names = \array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());

        self::assertNotContains(self::COOKIE, $names);
    }

    #[TestDox("L'écran joueur s'abonne dès qu'il s'affiche")]
    public function testThePlayerScreenSubscribesAsSoonAsItRenders(): void
    {
        $this->joins('Bob');

        $source = $this->client->getCrawler()->filter('[data-controller~="symfony--ux-turbo--mercure-turbo-stream"]');
        self::assertCount(1, $source);

        $listened = \json_decode(
            (string) $source->attr('data-symfony--ux-turbo--mercure-turbo-stream-topics-value'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($listened);
        self::assertSame($this->allowedChannels(), \array_values($listened));
    }

    /**
     * Entre dans la partie et suit la redirection : c'est l'écran joueur qui
     * délivre le jeton, pas le formulaire.
     */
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

    private function subscriptionCookie(): Cookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if (self::COOKIE === $cookie->getName()) {
                return $cookie;
            }
        }

        self::fail('L\'écran joueur n\'a posé aucun jeton d\'abonnement Mercure.');
    }

    /**
     * @return list<string>
     */
    private function allowedChannels(): array
    {
        $games = \explode('.', (string) $this->subscriptionCookie()->getValue());
        self::assertCount(3, $games);

        $loaded = \json_decode((string) \base64_decode(\strtr($games[1], '-_', '+/'), true), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($loaded);
        self::assertArrayHasKey('mercure', $loaded);
        self::assertIsArray($loaded['mercure']);
        self::assertArrayHasKey('subscribe', $loaded['mercure']);
        self::assertIsArray($loaded['mercure']['subscribe']);

        $channels = [];

        foreach ($loaded['mercure']['subscribe'] as $channel) {
            self::assertIsString($channel);
            $channels[] = $channel;
        }

        return $channels;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }
}
