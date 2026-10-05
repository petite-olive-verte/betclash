<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * GitHub dans les tests (#249) : la fabrique de réponses du client HTTP. Elle
 * retient chaque requête et rend la réponse qu'on lui a dictée, 201 par
 * défaut. Rien ne sort vers api.github.com.
 *
 * Statique pour la même raison que `SpyHub` : le noyau redémarre entre deux
 * requêtes de test. Chaque cas la remet à zéro par `forget()`.
 */
final class GitHubStub
{
    /** @var list<array{method: string, url: string, headers: list<string>, json: array<string, mixed>}> */
    private static array $requests = [];

    private static ?MockResponse $next = null;

    public static function forget(): void
    {
        self::$requests = [];
        self::$next = null;
    }

    /** @param array<string, mixed> $json */
    public static function answers(int $status, array $json): void
    {
        self::$next = new MockResponse((string) \json_encode($json), ['http_code' => $status]);
    }

    public static function answersRaw(int $status, string $body): void
    {
        self::$next = new MockResponse($body, ['http_code' => $status]);
    }

    /** La requête n'atteint jamais GitHub : DNS, connexion refusée. */
    public static function isUnreachable(): void
    {
        self::$next = new MockResponse('', ['error' => 'Could not resolve host: api.github.com']);
    }

    /**
     * GitHub ne répond pas avant que le délai total ne tombe, tel que le dit
     * `CurlHttpClient`, le client de la production (ext-curl est dans l'image).
     */
    public static function timesOut(): void
    {
        self::$next = new MockResponse('', ['error' => 'Operation timed out after 4000 milliseconds with 0 bytes received for "https://api.github.com/repos/petite-olive-verte/betclash/issues".']);
    }

    /** @return array{method: string, url: string, headers: list<string>, json: array<string, mixed>} */
    public static function lastRequest(): array
    {
        return self::$requests[\array_key_last(self::$requests) ?? throw new \LogicException('GitHub n\'a reçu aucune requête.')];
    }

    public static function requestCount(): int
    {
        return \count(self::$requests);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        /** @var list<string> $headers */
        $headers = $options['headers'] ?? [];
        /** @var array<string, mixed> $json */
        $json = \json_decode(\is_string($options['body'] ?? null) ? $options['body'] : '[]', true) ?? [];
        self::$requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'json' => $json];

        return self::$next ?? new MockResponse((string) \json_encode(['number' => 1]), ['http_code' => 201]);
    }
}
