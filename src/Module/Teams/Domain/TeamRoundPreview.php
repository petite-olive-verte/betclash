<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

use App\Module\Games\Contract\CatalogueEntry;

/**
 * Le tour d'équipes tel que le desk le lit avant de le publier (#148) : son
 * jeu, ses matchs, l'équipe au repos, et de quoi l'écrire en français, le nom
 * des équipes que la rotation ne connaît que par leur identifiant.
 *
 * Rien de tout cela n'est en base : un aperçu qu'on ne publie pas ne laisse
 * aucune trace. Il vit dans la session du desk, entre les deux gestes.
 */
final readonly class TeamRoundPreview
{
    /**
     * @param array<string, string> $names équipe => nom
     */
    public function __construct(
        public int $number,
        public CatalogueEntry $game,
        public TeamRoundPairing $pairing,
        public array $names = [],
    ) {
    }

    /** Le nom d'une équipe, ou son identifiant si la partie a changé sous nos pieds. */
    public function nameOf(string $teamId): string
    {
        return $this->names[$teamId] ?? $teamId;
    }
}
