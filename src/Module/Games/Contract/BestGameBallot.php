<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

/**
 * Un scrutin du meilleur jeu, tel que les écrans le montrent.
 *
 * Ouvert, il ne dit **que** combien ont voté, jamais qui mène : chacun verrait
 * sinon le résultat avant d'aller voter (ADR-016). Dépouillé, il porte le jeu
 * élu — ou rien, si personne n'a voté.
 */
final readonly class BestGameBallot
{
    /**
     * @param list<BallotGame> $games les jeux en lice, dans l'ordre du catalogue
     */
    public function __construct(
        public string $label,
        public bool $open,
        public array $games,
        public int $voters,
        public ?ElectedGame $elected,
    ) {
    }
}
