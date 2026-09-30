<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Un jeu tel que l'organisateur vient de le taper dans l'assistant (#173),
 * brut : c'est `AddGame` qui juge le nom, le format et la durée.
 */
final readonly class GameDraft
{
    public function __construct(
        public string $name = '',
        public string $material = '',
        public string $rules = '',
        public string $win = '',
        public string $format = '',
        public string $duration = '',
    ) {
    }

    /**
     * @param array<array-key, mixed> $form
     */
    public static function fromForm(array $form): self
    {
        $field = static fn (string $key): string => \is_scalar($form[$key] ?? null) ? \trim((string) $form[$key]) : '';

        return new self($field('name'), $field('material'), $field('rules'), $field('win'), $field('format'), $field('duration'));
    }
}
