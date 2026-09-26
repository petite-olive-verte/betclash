<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Un jeu du catalogue tel que les autres modules ont le droit de le lire : son
 * identifiant et son nom.
 *
 * Ni règles, ni matériel, ni parrain, et plus de capacité en terrains depuis
 * MVP-13b (#99) : ce que le tour ignore, il ne peut pas s'y appuyer par
 * distraction.
 */
final readonly class CatalogueEntry
{
    public function __construct(
        public Uuid $id,
        public string $name,
    ) {
    }
}
