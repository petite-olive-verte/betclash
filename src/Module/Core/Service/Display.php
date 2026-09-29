<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Theme;

/**
 * Ce qu'un écran a besoin de savoir pour s'afficher : le mode, et quand il
 * changera (#139).
 *
 * Les instants de bascule partent en millisecondes, déjà calculés dans le
 * fuseau de la partie : l'écran n'a plus qu'à armer un minuteur, et aucun
 * calcul de fuseau ne descend au navigateur.
 */
final readonly class Display
{
    /**
     * @param list<array{at: int, brings: string}> $switches
     */
    public function __construct(
        public Theme $theme,
        public array $switches,
    ) {
    }
}
