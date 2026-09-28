<?php

declare(strict_types=1);

namespace App\Module\Admin\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Le commissaire a sanctionné (doc/01-architecture.md §3).
 *
 * Duels l'écoute pour rejouer le classement — les points sont à lui —, et
 * Betting pour retirer les jetons quand il y en a : le livre est à lui.
 * Personne d'autre ne touche à ce que la sanction coûte.
 */
final readonly class PenaltyApplied
{
    public function __construct(
        public Uuid $penaltyId,
        public Uuid $eventId,
        public Uuid $participantId,
        public int $points,
        public int $tokens,
        public string $reason,
        public Uuid $appliedBy,
    ) {
    }
}
