<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Une équipe et son slogan (#279). Le mur n'en lit que `written()` : le texte
 * reste secret jusqu'au vote.
 */
final readonly class TeamSlogan
{
    public function __construct(
        public string $teamId,
        public string $name,
        public int $seed,
        public ?string $slogan,
    ) {
    }

    public function written(): bool
    {
        return null !== $this->slogan;
    }
}
