<?php

declare(strict_types=1);

namespace App\Shared\Config;

/**
 * L'identité de l'édition en cours : ce que `betclash:seed` inscrit en base.
 */
final readonly class EventConfig
{
    public \DateTimeImmutable $startsAt;

    public ?\DateTimeImmutable $endsAt;

    public function __construct(
        public string $name,
        public string $edition,
        public string $slug,
        public string $timezone,
        string $startsAt,
        ?string $endsAt = null,
    ) {
        $this->startsAt = new \DateTimeImmutable($startsAt);
        $this->endsAt = null === $endsAt ? null : new \DateTimeImmutable($endsAt);
    }
}
