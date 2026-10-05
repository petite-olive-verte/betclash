<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce qui part avec un retour sans que le joueur l'écrive (#249) : de quoi
 * retrouver la partie, même relancée sous un autre code, et le téléphone.
 */
final readonly class FeedbackContext
{
    public function __construct(
        public string $eventName,
        public string $joinCode,
        public string $eventId,
        public ?string $phase,
        public string $nickname,
        public string $role,
        public string $userAgent,
        public \DateTimeImmutable $sentAt,
    ) {
    }
}
