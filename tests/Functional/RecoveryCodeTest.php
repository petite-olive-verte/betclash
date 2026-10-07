<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le code de reprise à 4 chiffres (#192, ADR-044) : montré une fois à
 * l'entrée, tapé depuis un autre téléphone quand le pseudo est pris, tiré de
 * nouveau depuis les paramètres.
 */
final class RecoveryCodeTest extends WebTestCase
{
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

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Le code se montre une fois, juste après l'entrée")]
    public function testTheCodeShowsOnceRightAfterEntry(): void
    {
        $code = $this->joins('Alice');

        self::assertMatchesRegularExpression('/^\d{4}$/', $code);

        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorNotExists('#recovery-code');
    }

    #[TestDox('Le pseudo pris propose « C\'est toi ? », et le bon code rend la place sur ce téléphone')]
    public function testTheRightCodeGivesThePlaceBack(): void
    {
        $code = $this->joins('Alice');
        $oldPhone = $this->client->getCookieJar()->all();

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => 'alice', 'avatar' => 'panda', 'role' => 'player']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.claim', 'C\'est toi ?');

        $this->client->submitForm('Reprendre ma place', ['recovery' => $code]);

        self::assertResponseRedirects('/e/'.$this->code);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.identity__nickname', 'Alice');

        // L'ancien téléphone est déconnecté, comme avec le lien du commissaire.
        $this->client->getCookieJar()->clear();
        foreach ($oldPhone as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/e/'.$this->code);
        self::assertResponseRedirects('/j/'.$this->code);
    }

    #[TestDox('Un mauvais code est refusé, et le cinquième essai raté ferme la porte')]
    public function testAWrongCodeIsRefusedAndAttemptsAreCounted(): void
    {
        $code = $this->joins('Alice');
        $wrong = '0000' === $code ? '1111' : '0000';

        $this->client->getCookieJar()->clear();

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->claims('Alice', $wrong);
            self::assertSelectorTextContains('.claim .field__error', 'Ce n\'est pas le bon code');
        }

        // Même le bon code ne passe plus : le pseudo est verrouillé un moment.
        $this->claims('Alice', $code);
        self::assertSelectorTextContains('.claim .field__error', 'Trop d\'essais');
    }

    #[TestDox('« Afficher » tire un nouveau code : l\'ancien ne vaut plus')]
    public function testShowingDrawsANewCode(): void
    {
        $old = $this->joins('Alice');

        $this->client->request('GET', '/e/'.$this->code.'/settings');
        self::assertSelectorTextContains('#settings-code', '••••');
        $this->client->submitForm('Afficher');
        $this->client->followRedirect();

        $new = \trim($this->client->getCrawler()->filter('.settings__code')->text());
        self::assertMatchesRegularExpression('/^\d{4}$/', $new);

        $this->client->getCookieJar()->clear();

        if ($old !== $new) {
            $this->claims('Alice', $old);
            self::assertSelectorTextContains('.claim .field__error', 'Ce n\'est pas le bon code');
        }

        $this->claims('Alice', $new);
        self::assertResponseRedirects('/e/'.$this->code);
    }

    private function claims(string $nickname, string $code): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => 'panda', 'role' => 'player']);
        $this->client->submitForm('Reprendre ma place', ['recovery' => $code]);
    }

    /**
     * Entre, et rend le code montré à l'entrée.
     *
     * L'avatar est fixé, et ce n'est pas `panda`, celui du téléphone qui
     * réclame la place : un avatar se prend une fois par partie, et le
     * compteur partagé d'`Avatars` finissait par tomber sur `panda` selon
     * l'ordre de la suite. La réclamation butait alors sur l'avatar avant
     * d'atteindre « C'est toi ? ».
     */
    private function joins(string $nickname): string
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => 'renard', 'role' => 'player']);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        return \trim($crawler->filter('#recovery-code')->text());
    }
}
