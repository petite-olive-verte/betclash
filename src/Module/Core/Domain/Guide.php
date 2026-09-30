<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le guide du desk pour le moment de la partie (#167) : un titre, et les
 * étapes dans l'ordre où on les fait.
 */
final readonly class Guide
{
    /**
     * @param list<GuideStep> $steps
     */
    public function __construct(
        public string $title,
        public array $steps,
    ) {
    }

    /** La première étape encore à faire : celle que la barre du desk rappelle. */
    public function next(): ?GuideStep
    {
        foreach ($this->steps as $step) {
            if ($step->isPending()) {
                return $step;
            }
        }

        return null;
    }
}
