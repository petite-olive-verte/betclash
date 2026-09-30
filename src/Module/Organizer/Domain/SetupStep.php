<?php

declare(strict_types=1);

namespace App\Module\Organizer\Domain;

/**
 * Les six étapes de l'assistant de création (#172 à #175), dans l'ordre. La
 * valeur est le numéro qu'affiche la colonne de gauche et que retient
 * `Event::$setupStep` ; le slug est celui de l'URL.
 */
enum SetupStep: int
{
    case Event = 1;
    case Format = 2;
    case Scoring = 3;
    case Games = 4;
    case Staff = 5;
    case Recap = 6;

    public function label(): string
    {
        return match ($this) {
            self::Event => 'L\'évènement',
            self::Format => 'Le format',
            self::Scoring => 'Points & jetons',
            self::Games => 'Les jeux',
            self::Staff => 'L\'organisation',
            self::Recap => 'Récap',
        };
    }

    public function slug(): string
    {
        return match ($this) {
            self::Event => 'evenement',
            self::Format => 'format',
            self::Scoring => 'points',
            self::Games => 'jeux',
            self::Staff => 'organisation',
            self::Recap => 'recap',
        };
    }

    /** Le gabarit de l'étape, sous `templates/organizer/setup/`. */
    public function template(): string
    {
        return \strtolower($this->name);
    }

    public static function fromSlug(string $slug): ?self
    {
        foreach (self::cases() as $step) {
            if ($slug === $step->slug()) {
                return $step;
            }
        }

        return null;
    }

    /**
     * L'étape a-t-elle déjà son écran ? Les jeux, l'organisation et le récap
     * arrivent avec #173 à #175 ; d'ici là, l'assistant s'arrête aux points.
     */
    public function isOpen(): bool
    {
        return $this->value <= self::Scoring->value;
    }

    public function next(): ?self
    {
        $next = self::tryFrom($this->value + 1);

        return null !== $next && $next->isOpen() ? $next : null;
    }

    public function previous(): ?self
    {
        return self::tryFrom($this->value - 1);
    }
}
