<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Le tour d'équipes que la rotation propose (#148) : ses matchs dans leur
 * ordre de passage, et l'équipe au repos quand leur nombre est impair.
 *
 * Le pendant de `Duels\Domain\Pairing`, avec une différence voulue : le samedi
 * pourvoit la place vide par un joker, le dimanche la laisse vide et nomme
 * l'équipe qui se repose (ADR-029).
 */
final readonly class TeamRoundPairing
{
    /**
     * @param list<TeamPairing> $matches
     * @param ?string           $resting  l'équipe sans adversaire ce tour-ci, nulle à nombre pair
     * @param list<string>      $warnings phrases lisibles, en français, pour l'aperçu du desk
     */
    public function __construct(
        public array $matches,
        public ?string $resting = null,
        public array $warnings = [],
    ) {
    }
}
