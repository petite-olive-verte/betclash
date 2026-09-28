<?php

declare(strict_types=1);

namespace App\Module\Admin\Service;

use App\Module\Admin\Contract\PenaltyReaderInterface;
use App\Module\Admin\Repository\PenaltyRepository;
use App\Module\Core\Entity\Event;

/**
 * Les points retirés, aplatis pour sortir d'Admin (MVP-26).
 */
final readonly class PenaltyReader implements PenaltyReaderInterface
{
    public function __construct(private PenaltyRepository $penalties)
    {
    }

    public function pointsByParticipant(Event $event): array
    {
        return $this->penalties->pointsByParticipant($event);
    }
}
