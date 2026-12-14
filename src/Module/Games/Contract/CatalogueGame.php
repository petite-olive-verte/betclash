<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Un jeu du catalogue tel que l'assistant de l'organisateur le montre (#173) :
 * son nom, son format (libellé et icône de `GameFormat`), sa durée, son
 * matériel.
 */
final readonly class CatalogueGame
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $formatLabel,
        public string $formatIcon,
        public int $minutes,
        public string $material,
        public ScoringMode $scoring = ScoringMode::Legs,
        public bool $opensBets = true,
        /** Un jeu d'équipe : lui seul choisit son mode de score (#276). */
        public bool $forTeams = false,
    ) {
    }
}
