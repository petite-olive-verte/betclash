<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Shared\Config\BetclashConfig;
use App\Tests\Support\Avatars;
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

    #[TestDox("L'essentiel tient en quatre cartes, la première seule visible : les points, le joker, les jetons, le programme")]
    public function testTheEssentialsFitInFourCardsTheFirstOneShown(): void
    {
        $crawler = $this->joins('Alice');

        $cards = $crawler->filter('.essentials__card');
        self::assertCount(4, $cards);
        self::assertNull($cards->eq(0)->attr('hidden'));

        foreach ([1, 2, 3] as $later) {
            self::assertNotNull($cards->eq($later)->attr('hidden'));
        }

        self::assertSame(
            ['Les points', 'Le joker', 'Les jetons'],
            $cards->slice(0, 3)->each(static fn (\Symfony\Component\DomCrawler\Crawler $card): string => $card->filter('.essentials__title')->text()),
        );
    }

    #[TestDox('La carte des points donne le barème de la partie, ligne par ligne, et la pénalité du match arrangé')]
    public function testThePointsCardGivesTheScaleOfTheEventAndTheFixedMatchPenalty(): void
    {
        $crawler = $this->joins('Alice');
        $duels = self::getContainer()->get(BetclashConfig::class)->defaultRules->duels;

        $card = $crawler->filter('.essentials__card')->eq(0);
        $rows = $card->filter('.essentials__scale-row')->each(static fn (\Symfony\Component\DomCrawler\Crawler $row): string => $row->text());

        self::assertStringContainsString(\sprintf('%d manches', $duels->legsToWin), $card->text());
        // Une ligne par score du barème, plus celle du match arrangé.
        self::assertCount(\count($duels->points) + 1, $rows);
        self::assertSame('Gagné 3 – 0 4 pts', $rows[0]);
        self::assertSame('Perdu 2 – 3 1 pt', $rows[3]);
        self::assertSame('Perdu 0 – 3 0 pt', $rows[5]);
        self::assertSame('Match arrangé −3 pts', $rows[6]);
    }

    #[TestDox('La carte du joker dit quand il existe, et ce que le duel compte pour chacun')]
    public function testTheJokerCardSaysWhenItExistsAndWhatTheDuelCountsForEach(): void
    {
        $card = $this->joins('Alice')->filter('.essentials__card')->eq(1)->text();

        self::assertStringContainsString('nombre impair', $card);
        self::assertStringContainsString('deux duels', $card);
        self::assertStringContainsString('ni point, ni jeton', $card);
        self::assertStringContainsString('comme un autre', $card);
        self::assertStringContainsString('Bob (joker)', $card);
    }

    #[TestDox('Les cartes portent les chiffres de la partie : cagnotte, primes, plafond de mise, programme, titres')]
    public function testTheCardsCarryTheFiguresOfTheEvent(): void
    {
        $crawler = $this->joins('Alice');
        $rules = self::getContainer()->get(BetclashConfig::class)->defaultRules;

        $cards = $crawler->filter('.essentials__card');
        self::assertStringContainsString(\sprintf('Tu en as %d.', $rules->betting->startingTokens), $cards->eq(2)->text());
        self::assertStringContainsString(\sprintf('Un duel gagné : +%d jetons', $rules->betting->rewards->duelWon), $cards->eq(2)->text());
        self::assertStringContainsString(\sprintf('%d %% de ta cagnotte', (int) \round($rules->betting->maxStakeRatio * 100)), $cards->eq(2)->text());
        self::assertCount(4, $cards->eq(3)->filter('.essentials__phase'));
        self::assertCount(\count($rules->titles), $cards->eq(3)->filter('.essentials__title-chip'));
        self::assertStringContainsString('Champion absolu', $cards->eq(3)->filter('.essentials__title-chip--top')->text());
    }

    private function joins(string $nickname): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => 'player',
        ]);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
