<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Entity\RankingSnapshot;
use App\Module\Duels\Repository\RankingSnapshotRepository;

/**
 * Le classement individuel, aplati pour sortir de Duels (MVP-17).
 *
 * L'ordre est celui qui a été écrit — rang, puis identifiant — et non un tri
 * refait ici : deux joueurs à égalité échangeraient leur ligne à chaque
 * rafraîchissement.
 */
final readonly class RankingReader implements RankingReaderInterface
{
    public function __construct(private RankingSnapshotRepository $snapshots)
    {
    }

    public function individual(Event $event): array
    {
        return \array_map(
            static fn (RankingSnapshot $snapshot): RankedPlayer => new RankedPlayer(
                $snapshot->getParticipant()->getId()->toRfc4122(),
                $snapshot->getParticipant()->getNickname(),
                $snapshot->getParticipant()->getAvatar(),
                $snapshot->getRank(),
                $snapshot->getPoints(),
                $snapshot->getWins(),
                $snapshot->getLosses(),
                $snapshot->getLegsDiff(),
                $snapshot->getBuchholz(),
                $snapshot->getPenalty(),
                $snapshot->getPreviousRank(),
            ),
            $this->snapshots->individual($event),
        );
    }
}
