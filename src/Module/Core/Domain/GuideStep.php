<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Une étape du guide du desk (#167) : ce qu'il y a à faire, où, et si c'est
 * fait.
 *
 * `done` vaut `null` pour une étape qui n'a pas d'état lisible — un réglage à
 * vérifier, un geste « seulement si besoin » : le guide la montre sans la
 * cocher ni la réclamer.
 */
final readonly class GuideStep
{
    public function __construct(
        public string $icon,
        public string $label,
        public string $hint,
        public ?string $route,
        public ?bool $done,
    ) {
    }

    /** Une étape que le commissaire doit encore faire. */
    public function isPending(): bool
    {
        return false === $this->done;
    }
}
