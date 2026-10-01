<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Shared\Config\BetclashConfig;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La première arrivée (#212, artboards « Joueur · Info-bulle » et « Joueur ·
 * Essentiel 1, 2, 3 ») : une info-bulle pointe le bouton « ? » une seule
 * fois, et « l'essentiel » dit la partie en trois cartes.
 */
final class PlayerEssentialsTest extends WebTestCase
{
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

    #[TestDox('À la première arrivée, une info-bulle pointe le bouton « ? »')]
    public function testOnFirstArrivalAHintPointsAtTheButton(): void
    {
        $this->joins('Alice');

        self::assertSelectorTextContains('.hint', 'Première fois ici ?');
        self::assertSelectorTextContains('.hint', 'Plus tard');
        self::assertSelectorTextContains('.hint', 'Voir');
        self::assertSelectorExists('.identity .essentials-open');
    }

    #[TestDox("L'info-bulle ne revient pas, le bouton « ? » reste")]
    public function testTheHintDoesNotComeBackButTheButtonStays(): void
    {
        $this->joins('Alice');

        $this->client->request('GET', '/e/'.$this->code);

        self::assertSelectorNotExists('.hint');
        self::assertSelectorExists('.identity .essentials-open');
        self::assertSelectorExists('dialog.essentials');
    }

    #[TestDox("L'essentiel tient en trois cartes, la première seule visible")]
    public function testTheEssentialsFitInThreeCardsTheFirstOneShown(): void
    {
        $crawler = $this->joins('Alice');

        $cards = $crawler->filter('.essentials__card');
        self::assertCount(3, $cards);
        self::assertNull($cards->eq(0)->attr('hidden'));
        self::assertNotNull($cards->eq(1)->attr('hidden'));
        self::assertNotNull($cards->eq(2)->attr('hidden'));
        self::assertStringContainsString('Deux économies', $cards->eq(0)->text());
        self::assertStringContainsString('Ce sont les mises', $cards->eq(1)->text());
    }

    #[TestDox('Les cartes portent les chiffres de la partie : cagnotte, plafond de mise, programme, titres')]
    public function testTheCardsCarryTheFiguresOfTheEvent(): void
    {
        $crawler = $this->joins('Alice');
        $rules = self::getContainer()->get(BetclashConfig::class)->defaultRules;

        $cards = $crawler->filter('.essentials__card');
        self::assertStringContainsString(\sprintf('Tu en as %d.', $rules->betting->startingTokens), $cards->eq(0)->text());
        self::assertStringContainsString(\sprintf('%d %% de ta cagnotte', (int) \round($rules->betting->maxStakeRatio * 100)), $cards->eq(1)->text());
        self::assertCount(5, $cards->eq(2)->filter('.essentials__phase'));
        self::assertCount(\count($rules->titles), $cards->eq(2)->filter('.essentials__title-chip'));
        self::assertStringContainsString('Champion absolu', $cards->eq(2)->filter('.essentials__title-chip--top')->text());
    }

    private function joins(string $nickname): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => 'renard',
            'role' => 'player',
        ]);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
