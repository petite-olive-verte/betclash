<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Titles\Contract\RankedSum;
use App\Module\Titles\Contract\RankSumReaderInterface;
use App\Module\Titles\Domain\RankSum;
use App\Module\Titles\Domain\RankSumRow;

/**
 * Le classement total, assemblé depuis les quatre classements (MVP-24, #138).
 *
 * La population est celle du classement des duels — les joueurs — et les
 * classements de personnes y sont projetés avant d'être sommés. Le rang
 * d'équipe, lui, reste celui de l'équipe (voir `RankSum`).
 */
final readonly class RankSumBoard implements RankSumReaderInterface
{
    public function __construct(
        private RankingReaderInterface $duels,
        private TeamReaderInterface $teams,
        private BettorRankingReaderInterface $bettors,
        private CreatorRankingReaderInterface $creators,
    ) {
    }

    public function ranking(Event $event): array
    {
        $individual = $this->duels->individual($event);

        if ([] === $individual) {
            return [];
        }

        $players = [];
        $population = [];

        foreach ($individual as $row) {
            $population[] = $row->participantId;
            $players[$row->participantId] = $row;
        }

        $teamRanks = [];

        foreach ($this->teams->ranking($event) as $team) {
            foreach ($this->teams->membersOf($event, $team->teamId) as $member) {
                $teamRanks[$member->participantId] = $team->rank;
            }
        }

        return \array_map(
            static fn (RankSumRow $row): RankedSum => new RankedSum(
                $row->participantId,
                $players[$row->participantId]->nickname,
                $players[$row->participantId]->avatar,
                $row->rank,
                $row->total,
                $row->ranks[0],
                $row->ranks[1],
                $row->ranks[2],
                $row->ranks[3],
            ),
            RankSum::of(
                $population,
                $this->ranksOf($individual),
                $teamRanks,
                $this->ranksOf($this->bettors->bettors($event)),
                $this->ranksOf($this->creators->creators($event)),
            ),
        );
    }

    /**
     * @param list<object{participantId: string, rank: int}> $rows
     *
     * @return array<string, int>
     */
    private function ranksOf(array $rows): array
    {
        $ranks = [];

        foreach ($rows as $row) {
            $ranks[$row->participantId] = $row->rank;
        }

        return $ranks;
    }
}
