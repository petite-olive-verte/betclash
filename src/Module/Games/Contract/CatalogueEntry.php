<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Un jeu du catalogue tel que les autres modules ont le droit de le lire :
 * son identifiant, son nom, et le nombre de duels qu'il peut porter en même
 * temps (doc/08-appariement-suisse.md §1).
 *
 * Ni règles, ni matériel, ni parrain : ce que l'appariement ignore, il ne
 * peut pas s'y appuyer par distraction.
 */
final readonly class CatalogueEntry
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public int $tables,
    ) {
    }
}
