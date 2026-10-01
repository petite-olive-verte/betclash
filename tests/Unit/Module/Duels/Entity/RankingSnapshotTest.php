<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Duels\Entity;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Domain\RankingRow;
use App\Module\Duels\Entity\RankingSnapshot;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le rang d'avant, que la ligne épinglée du téléphone lit en « ↑1 » (#189).
 */
final class RankingSnapshotTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox("Une ligne neuve n'a pas d'avant")]
    public function testANewLineHasNoPreviousRank(): void
    {
        $snapshot = $this->snapshot();
        $snapshot->record(self::row(4));

        self::assertNull($snapshot->getPreviousRank());
    }

    #[TestDox('Le rang qui change garde celui qu\'il quitte')]
    public function testAChangingRankKeepsTheOneItLeaves(): void
    {
        $snapshot = $this->snapshot();
        $snapshot->record(self::row(4));
        $snapshot->record(self::row(2));

        self::assertSame(4, $snapshot->getPreviousRank());
    }

    #[TestDox("Un recalcul qui laisse le rang en place garde le mouvement d'avant")]
    public function testARecomputationThatKeepsTheRankKeepsTheMovement(): void
    {
        $snapshot = $this->snapshot();
        $snapshot->record(self::row(4));
        $snapshot->record(self::row(2));
        $snapshot->record(self::row(2));

        self::assertSame(4, $snapshot->getPreviousRank());
    }

    #[TestDox('Le mouvement se compte en places gagnées, négatif quand on descend')]
    public function testTheMovementCountsPlacesGained(): void
    {
        self::assertSame(2, self::ranked(2, 4)->movement());
        self::assertSame(-3, self::ranked(7, 4)->movement());
        self::assertSame(0, self::ranked(5, null)->movement());
    }

    private function snapshot(): RankingSnapshot
    {
        $event = new Event('Olympiade', 'Édition 2', 'olympiade', 'Europe/Paris', new \DateTimeImmutable(), null, JoinCode::fromString('ABC234'), self::theEditionRules());

        return new RankingSnapshot($event, new Participant($event, Nickname::fromString('Bob'), 'renard', ParticipantRole::Player));
    }

    private static function row(int $rank): RankingRow
    {
        return new RankingRow('p', $rank, 3, 1, 0, 3, 0, 0);
    }

    private static function ranked(int $rank, ?int $previous): RankedPlayer
    {
        return new RankedPlayer('p', 'Bob', 'renard', $rank, 3, 1, 0, 3, 0, 0, $previous);
    }
}
