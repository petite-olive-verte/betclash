<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Entity\Participant;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * L'abonnement temps réel d'un écran : le jeton que Symfony lui délivre, et ce
 * qu'il l'autorise à écouter (doc/07-temps-reel.md §4, doc/10-securite.md §1).
 */
final class TempsReelTest extends WebTestCase
{
    /**
     * Le hub parle le protocole 0.x : le jeton d'abonnement voyage dans ce
     * cookie, et les canaux permis sont listés sous la revendication `mercure`.
     */
    private const string COOKIE = 'mercureAuthorization';

    private KernelBrowser $client;

    private string $code;

    private Uuid $evenement;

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
        $this->evenement = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    public function testLEcranJoueurRepartAvecSonJetonDAbonnement(): void
    {
        $this->rejoint('Bob');

        $cookie = $this->cookieDAbonnement();
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        self::assertSame('/.well-known/mercure', $cookie->getPath());
    }

    public function testLeJetonOuvreLesCanauxDeLaPartieEtCeluiDuJoueur(): void
    {
        $this->rejoint('Bob');

        $autorises = $this->canauxAutorises();

        foreach (Topic::publicSelectors($this->evenement) as $canal) {
            self::assertContains($canal, $autorises);
        }

        self::assertContains(Topic::participant($this->evenement, $this->participant('Bob')->getId()), $autorises);
    }

    public function testLeJetonDUnJoueurNOuvrePasLeCanalDUnAutre(): void
    {
        $this->rejoint('Bob');
        $this->client->getCookieJar()->clear();
        $this->rejoint('Alice');

        self::assertNotContains(
            Topic::participant($this->evenement, $this->participant('Bob')->getId()),
            $this->canauxAutorises(),
        );
    }

    public function testAucunJetonSansSessionDansLaPartie(): void
    {
        $this->client->request('GET', '/e/'.$this->code);

        $response = $this->client->getResponse();
        $noms = \array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());

        self::assertNotContains(self::COOKIE, $noms);
    }

    public function testLEcranJoueurSAbonneDesQuIlSAffiche(): void
    {
        $this->rejoint('Bob');

        $source = $this->client->getCrawler()->filter('[data-controller~="symfony--ux-turbo--mercure-turbo-stream"]');
        self::assertCount(1, $source);

        $ecoutes = \json_decode(
            (string) $source->attr('data-symfony--ux-turbo--mercure-turbo-stream-topics-value'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($ecoutes);
        self::assertSame($this->canauxAutorises(), \array_values($ecoutes));
    }

    /**
     * Entre dans la partie et suit la redirection : c'est l'écran joueur qui
     * délivre le jeton, pas le formulaire.
     */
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

    private function cookieDAbonnement(): Cookie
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
    private function canauxAutorises(): array
    {
        $parties = \explode('.', (string) $this->cookieDAbonnement()->getValue());
        self::assertCount(3, $parties);

        $charge = \json_decode((string) \base64_decode(\strtr($parties[1], '-_', '+/'), true), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($charge);
        self::assertArrayHasKey('mercure', $charge);
        self::assertIsArray($charge['mercure']);
        self::assertArrayHasKey('subscribe', $charge['mercure']);
        self::assertIsArray($charge['mercure']['subscribe']);

        $canaux = [];

        foreach ($charge['mercure']['subscribe'] as $canal) {
            self::assertIsString($canal);
            $canaux[] = $canal;
        }

        return $canaux;
    }

    private function participant(string $pseudo): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $pseudo]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }
}
