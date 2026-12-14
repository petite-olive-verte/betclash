<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Teams\Contract\PendingTeamMatchesReaderInterface;
use App\Module\Teams\Repository\TeamBattleRepository;
use App\Module\Teams\Repository\TeamMatchRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que Teams laisse lire de ses matchs en suspens (MVP-21).
 */
final readonly class PendingTeamMatchesReader implements PendingTeamMatchesReaderInterface
{
    public function __construct(
        private TeamMatchRepository $matches,
        private TeamBattleRepository $battles,
    ) {
    }

    public function pendingTeamMatchIds(Uuid $phaseId): array
    {
        return $this->matches->pendingIdsOfPhase($phaseId);
    }

    public function pendingTeamBattleIds(Uuid $phaseId): array
    {
        return $this->battles->pendingIdsOfPhase($phaseId);
    }
}
