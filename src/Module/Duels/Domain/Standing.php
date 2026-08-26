<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

use App\Module\Duels\Domain\Exception\InvalidPairingInput;

/**
 * La ligne de classement d'un joueur au moment où l'on apparie
 * (doc/08-appariement-suisse.md §2). Le départage est celui du §6 : points,
 * puis Buchholz, puis différence de manches — l'aléa seedé tranche le reste.
 *
 * Value object pur : le participant n'est qu'un identifiant, l'appariement
 * n'a besoin de rien d'autre.
 */
final readonly class Standing
{
    public function __construct(
        public string $participantId,
        public int $points = 0,
        public int $buchholz = 0,
        public int $legsDiff = 0,
    ) {
        if ('' === $participantId) {
            throw new InvalidPairingInput('Un joueur du classement doit avoir un identifiant.');
        }
    }
}
