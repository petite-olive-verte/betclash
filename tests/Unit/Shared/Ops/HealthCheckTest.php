<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Ops;

use App\Shared\Ops\HealthCheck;
use App\Shared\Realtime\Topic;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;

/**
 * Les deux sondes de `/health` (MVP-28, #29) : un `SELECT 1` pour la base, une
 * vraie publication pour le hub. C'est le seul endroit où les deux branches
 * d'échec s'obtiennent à volonté, donc le seul où l'on vérifie qu'une panne
 * est nommée dans le rapport et racontée au journal.
 *
 * Le hub se sonde en publiant, et non en lui disant bonjour : une clé de
 * publication désaccordée est précisément la panne qu'une réponse HTTP ne
 * verrait pas.
 */
#[CoversClass(HealthCheck::class)]
final class HealthCheckTest extends TestCase
{
    /** @var list<Update> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->published = [];
    }

    #[TestDox('Les deux sondes qui répondent font une installation qui sert')]
    public function testBothAnsweringProbesMakeAServingInstallation(): void
    {
        $report = $this->check()->report();

        self::assertTrue($report->isHealthy());
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'mercure' => 'ok']],
            $report->payload(),
        );
    }

    #[TestDox('La sonde du hub publie sur un canal privé, hors évènement')]
    public function testTheHubProbePublishesOnAPrivateChannelOutsideTheEvent(): void
    {
        $this->check()->report();

        self::assertCount(1, $this->published);
        self::assertSame([Topic::health()], $this->published[0]->getTopics());
        self::assertStringNotContainsString('/event/', Topic::health());
        self::assertTrue($this->published[0]->isPrivate());
    }

    #[TestDox('Une base morte nomme sa sonde et part au journal')]
    public function testADeadDatabaseNamesItsProbeAndGoesToTheLog(): void
    {
        $logger = new RecordingLogger();

        $report = $this->check(database: new \RuntimeException('connection refused'), logger: $logger)->report();

        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ko', 'mercure' => 'ok']],
            $report->payload(),
        );
        self::assertCount(1, $logger->lines);
        self::assertStringContainsString('database', $logger->lines[0]);
    }

    #[TestDox('Un hub muet nomme sa sonde et part au journal')]
    public function testASilentHubNamesItsProbeAndGoesToTheLog(): void
    {
        $logger = new RecordingLogger();

        $report = $this->check(hub: new \RuntimeException('hub injoignable'), logger: $logger)->report();

        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ok', 'mercure' => 'ko']],
            $report->payload(),
        );
        self::assertCount(1, $logger->lines);
        self::assertStringContainsString('mercure', $logger->lines[0]);
    }

    #[TestDox('Les deux sondes tombées sont toutes deux nommées')]
    public function testBothFallenProbesAreBothNamed(): void
    {
        $logger = new RecordingLogger();

        $report = $this->check(
            database: new \RuntimeException('connection refused'),
            hub: new \RuntimeException('hub injoignable'),
            logger: $logger,
        )->report();

        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ko', 'mercure' => 'ko']],
            $report->payload(),
        );
        self::assertCount(2, $logger->lines);
    }

    /**
     * La sonde ne rend pas le détail de la panne : ce que le journal apprend
     * n'a pas à passer par la route, qui est publique.
     */
    #[TestDox("Le message de l'exception ne sort pas du journal")]
    public function testTheExceptionMessageNeverLeavesTheLog(): void
    {
        $report = $this->check(database: new \RuntimeException('password authentication failed'))->report();

        self::assertStringNotContainsString(
            'password',
            \json_encode($report->payload(), \JSON_THROW_ON_ERROR),
        );
    }

    private function check(
        ?\Throwable $database = null,
        ?\Throwable $hub = null,
        ?RecordingLogger $logger = null,
    ): HealthCheck {
        return new HealthCheck($this->connection($database), $this->hub($hub), $logger ?? new RecordingLogger());
    }

    private function connection(?\Throwable $failure): Connection
    {
        $connection = $this->createMock(Connection::class);
        $expectation = $connection->method('fetchOne')->with('SELECT 1');

        if ($failure instanceof \Throwable) {
            $expectation->willThrowException($failure);
        } else {
            $expectation->willReturn(1);
        }

        return $connection;
    }

    private function hub(?\Throwable $failure): MockHub
    {
        return new MockHub(
            'http://localhost/.well-known/mercure',
            new StaticTokenProvider('jeton-de-publication'),
            function (Update $update) use ($failure): string {
                if ($failure instanceof \Throwable) {
                    throw $failure;
                }

                $this->published[] = $update;

                return 'id-'.\count($this->published);
            },
        );
    }
}
