<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Entity\Participant;

/**
 * Ce que l'entrée dans la partie produit : le participant créé et le jeton de
 * session en clair, qui n'existe qu'ici et dans le cookie qu'on va poser.
 */
final readonly class JoinResult
{
    public function __construct(
        public Participant $participant,
        public string $token,
        /** Le code de reprise en clair, à montrer une fois (#192). */
        public string $recoveryCode = '',
    ) {
    }
}
