<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le filet de secours, vu du serveur (MVP-28, #29) : sur quels écrans il est
 * émis, et lequel demande en plus le point « hors ligne ».
 *
 * Ce qui s'observe ici, ce sont les attributs que le rendu porte — le
 * comportement du contrôleur JavaScript, lui, se joue au temps qui passe et se
 * vérifie de bout en bout.
 */
final class FallbackRefreshTest extends WebTestCase
{
    use StartsTheGame;

    /** Le jeton de l'écran maître, tel que `.env.test` le pose. */
    private const string TOKEN = 'jeton-de-l-ecran-maitre';

    /** Le filet, tel qu'il se lit dans la page. */
    private const string NET = '[data-controller~="fallback-refresh"]';

    /** Le point « hors ligne », cible optionnelle du même contrôleur. */
    private const string DOT = '[data-fallback-refresh-target="offline"]';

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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("L'écran joueur d'une partie lancée porte le filet")]
    public function testThePlayerScreenOfALaunchedGameCarriesTheNet(): void
    {
        $this->twoPlayers();
        self::startTheGameOf($this->code);

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(self::NET);
    }

    /**
     * Le lobby n'a pas de filet : `doc/07-temps-reel.md` §7 le borne à
     * l'évènement lancé. Une partie terminée n'en a donc pas non plus, et la
     * boucle s'éteint d'elle-même au rechargement suivant.
     */
    #[TestDox("L'écran joueur d'une partie ouverte ne le porte pas")]
    public function testThePlayerScreenOfAnOpenGameDoesNotCarryIt(): void
    {
        $this->joins('Alice');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::NET);
    }

    #[TestDox("L'écran maître porte le point « hors ligne »")]
    public function testTheMasterScreenCarriesTheOfflineDot(): void
    {
        $this->twoPlayers();
        self::startTheGameOf($this->code);

        $this->client->request('GET', '/e/'.$this->code.'/master?t='.self::TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(self::NET);
        self::assertSelectorExists(self::DOT);
    }

    /**
     * Le point est pour la salle, qui ne peut rien faire d'autre que regarder.
     * Un téléphone, lui, se recharge sans rien dire : son porteur n'a pas à
     * savoir pourquoi.
     */
    #[TestDox("L'écran joueur ne porte pas le point")]
    public function testThePlayerScreenDoesNotCarryTheDot(): void
    {
        $this->twoPlayers();
        self::startTheGameOf($this->code);

        $this->client->request('GET', '/e/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::DOT);
    }

    #[TestDox('Les autres écrans du joueur portent le filet eux aussi')]
    public function testTheOtherPlayerScreensCarryTheNetToo(): void
    {
        $this->twoPlayers();
        self::startTheGameOf($this->code);

        foreach (['/round', '/rankings', '/me'] as $screen) {
            $this->client->request('GET', '/e/'.$this->code.$screen);

            self::assertResponseIsSuccessful();
            self::assertSelectorExists(self::NET);
        }
    }

    /** Une partie ne se lance pas à moins de deux : Alice garde le téléphone. */
    private function twoPlayers(): void
    {
        $this->joins('Bob');
        $this->joins('Alice');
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

        self::assertResponseIsSuccessful();
    }
}
