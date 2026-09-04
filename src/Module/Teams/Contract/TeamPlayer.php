<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Un membre d'équipe, réduit à ce qui s'affiche (MVP-20).
 *
 * Le drapeau `captain` évite au lecteur de comparer des identifiants pour
 * poser la mention « cap. » de l'artboard « Maître · Draft ».
 */
final readonly class TeamPlayer
{
    public function __construct(
        public string $participantId,
        public string $nickname,
        public string $avatar,
        public bool $captain,
    ) {
    }
}
