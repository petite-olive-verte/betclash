<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Où en est le draft des capitaines (#193) : qui choisit, et à quel choix on
 * en est. Ce que le téléphone affiche en tête, pour chacun ; « c'est à toi »
 * pour le capitaine dont c'est le tour.
 */
final readonly class DraftTurn
{
    public function __construct(
        public string $teamId,
        public string $teamName,
        public ?string $captainId,
        /** Le choix en cours, à partir de 1. */
        public int $pick,
        /** Les choix du draft en tout : les joueurs à placer, capitaines exclus. */
        public int $picks,
    ) {
    }

    public function isFor(string $participantId): bool
    {
        return $participantId === $this->captainId;
    }
}
