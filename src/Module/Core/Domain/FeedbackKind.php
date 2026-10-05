<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/** Ce qu'un retour de joueur signale (#249) : un bug, ou une idée pour BetClash. */
enum FeedbackKind: string
{
    case Bug = 'bug';
    case Idea = 'idea';

    public function label(): string
    {
        return match ($this) {
            self::Bug => 'Un bug',
            self::Idea => 'Une idée',
        };
    }

    /** Le label GitHub du ticket : ceux que le dépôt connaît déjà. */
    public function githubLabel(): string
    {
        return match ($this) {
            self::Bug => 'bug',
            self::Idea => 'enhancement',
        };
    }
}
