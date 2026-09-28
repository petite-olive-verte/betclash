<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Le journal des tests : il retient ce qu'on lui dit au lieu de l'écrire.
 *
 * Les lignes sont rendues comme un vrai journal les rendrait — les
 * substitutions PSR-3 remplacées par leur valeur — pour qu'un cas de test
 * puisse affirmer sur ce que quelqu'un lira vraiment, et non sur la forme
 * interne du message.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $line = (string) $message;

        foreach ($context as $key => $value) {
            if (\is_scalar($value) || $value instanceof \Stringable) {
                $line = \str_replace('{'.$key.'}', (string) $value, $line);
            }
        }

        $this->lines[] = \sprintf('[%s] %s', \is_string($level) ? $level : \get_debug_type($level), $line);
    }
}
