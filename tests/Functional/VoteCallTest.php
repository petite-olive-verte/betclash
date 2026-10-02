<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Service\ChangePhase;
use App\Tests\Support\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * L'onglet Vote, signalé quand il s'ouvre (#179) : une pastille et une bulle
 * qui y mènent, jusqu'à ce que le téléphone ait ouvert la page de vote.
 */
final class VoteCallTest extends WebTestCase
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

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();

        // Deux joueurs pour pouvoir lancer ; le téléphone qui reste en main
        // est celui d'Alice.
        foreach (['Bob', 'Alice'] as $nickname) {
            $this->client->getCookieJar()->clear();
            $this->client->request('GET', '/j/'.$this->code);
            $this->client->submitForm('Entrer dans la partie', [
                'nickname' => $nickname,
                'avatar' => Avatars::next(),
                'role' => 'player',
            ]);
            $this->client->followRedirect();
        }
    }

    #[TestDox('Hors du vote, ni pastille ni bulle')]
    public function testOutsideTheBallotNothingIsSignalled(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/rankings');

        self::assertSelectorNotExists('.vote-call');
        self::assertSelectorNotExists('.nav__badge');
    }

    #[TestDox('Le vote ouvert, l\'onglet porte « Nouveau » et une bulle y mène')]
    public function testOnceTheBallotOpensTheTabIsSignalled(): void
    {
        $this->opensTheBallot();

        $crawler = $this->client->request('GET', '/e/'.$this->code.'/rankings');

        self::assertSelectorTextContains('.nav__badge', 'Nouveau');
        self::assertSelectorTextContains('.vote-call', 'Le vote du meilleur jeu est ouvert');
        self::assertSame('/e/'.$this->code.'/vote', $crawler->filter('a.vote-call')->attr('href'));
    }

    #[TestDox('Une fois la page de vote ouverte, l\'information disparaît')]
    public function testOnceTheVotePageIsOpenedTheSignalGoes(): void
    {
        $this->opensTheBallot();

        $this->client->request('GET', '/e/'.$this->code.'/vote');

        // Sur la page de vote elle-même, rien : on y est.
        self::assertSelectorNotExists('.vote-call');
        self::assertSelectorNotExists('.nav__badge');

        $this->client->request('GET', '/e/'.$this->code.'/rankings');

        self::assertSelectorNotExists('.vote-call');
        self::assertSelectorNotExists('.nav__badge');
        // L'onglet, lui, reste : on peut revenir sur son vote.
        self::assertSelectorTextContains('.nav', 'Vote');
    }

    private function opensTheBallot(): void
    {
        $phases = self::getContainer()->get(ChangePhase::class);
        $phases->start($this->event());

        while (PhaseKind::Vote !== $this->event()->getActivePhase()?->getKind()) {
            $phases->next($this->event());
        }
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['joinCode' => $this->code]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }
}
