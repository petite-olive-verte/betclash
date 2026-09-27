<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/**
 * Un constat de la vérification de mise en production, tel qu'il s'affiche à
 * l'installation.
 */
final readonly class ReadinessFinding
{
    public function __construct(
        public ReadinessLevel $level,
        public string $message,
    ) {
    }

    public static function error(string $message): self
    {
        return new self(ReadinessLevel::Error, $message);
    }

    public static function warning(string $message): self
    {
        return new self(ReadinessLevel::Warning, $message);
    }

    public function blocking(): bool
    {
        return ReadinessLevel::Error === $this->level;
    }
}
