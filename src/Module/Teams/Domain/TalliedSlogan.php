<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Un slogan dépouillé (#280) : ses points, ses premières et deuxièmes places,
 * et son rang.
 */
final readonly class TalliedSlogan
{
    public function __construct(
        public string $teamId,
        public string $teamName,
        public int $seed,
        public string $slogan,
        public int $points,
        public int $firsts,
        public int $seconds,
        public int $rank,
    ) {
    }

    /** Rien ne les sépare : ni les points, ni les premières, ni les deuxièmes places. */
    public function ties(self $other): bool
    {
        return [$this->points, $this->firsts, $this->seconds] === [$other->points, $other->firsts, $other->seconds];
    }

    public function at(int $rank): self
    {
        return new self($this->teamId, $this->teamName, $this->seed, $this->slogan, $this->points, $this->firsts, $this->seconds, $rank);
    }
}
