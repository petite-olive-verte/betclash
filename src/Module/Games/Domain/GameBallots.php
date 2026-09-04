<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Ce qu'un jeu a récolté à un scrutin : les rangs que les bulletins lui ont
 * donnés, et rien d'autre (MVP-23).
 *
 * Le nom voyage avec, parce que le dernier cran du départage s'y joue et que
 * le dépouillement doit rester pur — il ne va pas relire le catalogue.
 */
final readonly class GameBallots
{
    /**
     * @param list<int> $ranks les rangs reçus, un par bulletin
     */
    public function __construct(
        public string $gameId,
        public string $name,
        public array $ranks,
    ) {
    }
}
