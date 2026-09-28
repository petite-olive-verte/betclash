<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Shared\Realtime\Topic;
use App\Tests\Support\SpyHub;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /health` (MVP-28, #29) : la seule réponse à « est-ce que cette
 * installation sert ? », et la cible du healthcheck de la pile de production.
 *
 * La base est celle du conteneur, vraiment interrogée. Le hub, lui, est
 * l'espion des tests fonctionnels : c'est en le faisant casser qu'on obtient
 * le 503 sans débrancher quoi que ce soit.
 */
final class HealthTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();
    }

    protected function tearDown(): void
    {
        SpyHub::forget();

        parent::tearDown();
    }

    #[TestDox('La base et le hub qui répondent donnent un 200 et un état lisible')]
    public function testAnAnsweringDatabaseAndHubGiveA200AndAReadableState(): void
    {
        $this->client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'mercure' => 'ok']],
            $this->payload(),
        );
    }

    /**
     * `no-store` est ce que la route pose ; `private` est ce que Symfony ajoute
     * à toute réponse qui ne se dit pas publique. Les deux disent la même
     * chose à un intermédiaire : ne garde rien.
     */
    #[TestDox('La réponse ne se garde jamais en cache')]
    public function testTheAnswerIsNeverCached(): void
    {
        $this->client->request('GET', '/health');

        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
    }

    #[TestDox('La sonde du hub publie vraiment, sur le canal de la santé')]
    public function testTheHubProbeReallyPublishesOnTheHealthChannel(): void
    {
        $this->client->request('GET', '/health');

        self::assertCount(1, SpyHub::on(Topic::health()));
    }

    #[TestDox('Un hub tombé rend un 503 qui nomme sa sonde')]
    public function testAFallenHubGivesA503ThatNamesItsProbe(): void
    {
        SpyHub::breaks();

        $this->client->request('GET', '/health');

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ok', 'mercure' => 'ko']],
            $this->payload(),
        );
    }

    /**
     * La route est publique : qui la trouve n'apprend rien de la partie, ni de
     * ce qui tourne derrière (doc/10-securite.md).
     */
    #[TestDox("Un visiteur inconnu n'y apprend rien de l'évènement")]
    public function testAnUnknownVisitorLearnsNothingOfTheEvent(): void
    {
        $this->client->request('GET', '/health');

        $body = (string) $this->client->getResponse()->getContent();

        self::assertSame(['status', 'checks'], \array_keys($this->payload()));
        self::assertStringNotContainsString('betclash', \strtolower($body));
    }

    /** @return array<mixed> */
    private function payload(): array
    {
        $payload = \json_decode(
            (string) $this->client->getResponse()->getContent(),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($payload);

        return $payload;
    }
}
