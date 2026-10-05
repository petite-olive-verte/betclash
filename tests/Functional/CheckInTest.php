<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

/**
 * « Je suis là » (#185, artboard « Joueur · Ton duel annoncé ») : le joueur se
 * signale à sa table, le greffier le voit sur sa liste.
 */
final class CheckInTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private string $code;

    private Uuid $eventId;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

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

        $event = self::getContainer()->get(OlympiadeFixtures::class)->load();
        $this->code = $event->getJoinCode()->value;
        $this->eventId = $event->getId();

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox('Le joueur se signale, son écran le confirme, et le greffier le voit')]
    public function testThePlayerChecksInAndTheScorekeeperSeesIt(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish();

        $this->opens('Alice');
        self::assertSelectorTextContains('.focus__ready button', 'Je suis là');

        SpyHub::forget();
        $this->client->submitForm('Je suis là pour le passage '.$duel->getPosition());
        self::assertResponseRedirects('/e/'.$this->code);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.focus__ready-done', 'Le commissaire sait que tu es là');
        self::assertTrue($this->duel($duel)->isReady($this->participant('Alice')));

        // La ligne du duel repart au desk, sur le canal du duel.
        $pushed = \implode('', \array_map(
            static fn (Update $update): string => $update->getData(),
            SpyHub::on(Topic::duel($this->eventId, $duel->getId())),
        ));
        self::assertStringContainsString('target="desk-duel-'.$duel->getId()->toRfc4122().'"', $pushed);
        self::assertStringContainsString('row__ready', $pushed);

        // Et Bob lit qu'Alice l'attend.
        $this->opens('Bob');
        self::assertSelectorTextContains('.focus__ready-hint', 'Alice est déjà là');
    }

    #[TestDox("On ne se signale pas sur le duel d'un autre")]
    public function testNobodyChecksInOnSomeoneElsesDuel(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $this->joins('Chloé', 'spectator');
        $duel = $this->publish();

        $this->opens('Chloé');
        $this->client->request('POST', '/e/'.$this->code.'/ready', ['duel' => $duel->getId()->toRfc4122()]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.slip__error', 'Ce n\'est pas ton duel');
        self::assertFalse($this->duel($duel)->isReady($this->participant('Chloé')));
    }

    #[TestDox('Un duel lancé ne propose plus le bouton, et refuse la présence')]
    public function testAStartedDuelNoLongerOffersTheButton(): void
    {
        $this->joins('Alice');
        $this->joins('Bob');
        $duel = $this->publish();
        self::getContainer()->get(RecordLeg::class)($this->duel($duel), $this->participant('Alice'));

        $this->opens('Alice');
        self::assertSelectorNotExists('.focus__ready');

        $this->client->request('POST', '/e/'.$this->code.'/ready', ['duel' => $duel->getId()->toRfc4122()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.slip__error', 'Le duel a déjà commencé');
    }

    private function publish(): Duel
    {
        $event = self::getContainer()->get(EntityManagerInterface::class)->find(Event::class, $this->eventId);
        self::assertInstanceOf(Event::class, $event);
        self::startTheGame($event);

        $round = self::getContainer()->get(PublishRound::class)($event, self::getContainer()->get(GenerateRound::class)($event));

        return $round->getDuels()[0];
    }

    private function duel(Duel $duel): Duel
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $fresh = $entityManager->find(Duel::class, $duel->getId());
        self::assertInstanceOf(Duel::class, $fresh);

        return $fresh;
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);
        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function opens(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', '/e/'.$this->code);
        self::assertResponseIsSuccessful();
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => Avatars::next(), 'role' => $role]);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
