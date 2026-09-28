<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use Symfony\Component\HttpFoundation\Response;

/**
 * Le verdict de `/health` : ce que valent les sondes, et le code que la route
 * en tire (MVP-28, #29). Une seule sonde tombée refuse le feu vert — un hub
 * muet ne se rattrape pas par une base en forme.
 *
 * La charge utile ne porte que ça : ni message d'exception, ni version, ni un
 * mot de l'évènement. La route est publique, et une surveillance n'a pas à
 * renseigner qui passe par là (doc/10-securite.md).
 */
final readonly class HealthReport
{
    /** @param array<string, bool> $probes */
    private function __construct(private array $probes)
    {
    }

    /** @param array<string, bool> $probes le nom de chaque sonde, et si elle a répondu */
    public static function of(array $probes): self
    {
        return new self($probes);
    }

    public function isHealthy(): bool
    {
        return !\in_array(false, $this->probes, true);
    }

    public function statusCode(): int
    {
        return $this->isHealthy() ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE;
    }

    /** @return array{status: string, checks: array<string, string>} */
    public function payload(): array
    {
        return [
            'status' => $this->isHealthy() ? 'ok' : 'down',
            'checks' => \array_map(
                static fn (bool $answered): string => $answered ? 'ok' : 'ko',
                $this->probes,
            ),
        ];
    }
}
