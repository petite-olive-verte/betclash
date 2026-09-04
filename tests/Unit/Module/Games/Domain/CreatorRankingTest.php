<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Domain;

use App\Module\Games\Domain\CreatorRanking;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le rangement du classement des créateurs (MVP-23,
 * doc/03-flow-partie.md §8).
 *
 * Il cumule les points 3·2·1 des deux scrutins par parrain. Qui y figure
 * dépend des bulletins, et se vérifie par la page « Classements »
 * (`tests/Functional/PlayerRankingTest.php`).
 */
final class CreatorRankingTest extends TestCase
{
    #[TestDox('Le créateur le plus voté passe en tête')]
    public function testTheMostVotedCreatorComesFirst(): void
    {
        $rows = CreatorRanking::of(['alice' => 4, 'bob' => 11, 'chloe' => 7]);

        self::assertSame(['bob', 'chloe', 'alice'], \array_map(static fn ($row) => $row->participantId, $rows));
        self::assertSame([1, 2, 3], \array_map(static fn ($row) => $row->rank, $rows));
        self::assertSame([11, 7, 4], \array_map(static fn ($row) => $row->points, $rows));
    }

    #[TestDox('Deux créateurs à égalité partagent leur rang, et le suivant reprend le compte')]
    public function testTwoTiedCreatorsShareTheirRankAndTheNextResumesTheCount(): void
    {
        $rows = CreatorRanking::of(['alice' => 9, 'bob' => 9, 'chloe' => 2]);

        self::assertSame([1, 1, 3], \array_map(static fn ($row) => $row->rank, $rows));
        self::assertSame('chloe', $rows[2]->participantId);
    }

    #[TestDox('À points égaux, le classement sort deux fois pareil')]
    public function testAtEqualPointsTheStandingsComeOutTheSameTwice(): void
    {
        $first = CreatorRanking::of(['zoe' => 6, 'alice' => 6]);
        $second = CreatorRanking::of(['alice' => 6, 'zoe' => 6]);

        self::assertSame(
            \array_map(static fn ($row) => $row->participantId, $first),
            \array_map(static fn ($row) => $row->participantId, $second),
        );
    }

    #[TestDox('Sans un vote dépouillé, le classement est vide')]
    public function testWithoutATalliedVoteTheRankingIsEmpty(): void
    {
        self::assertSame([], CreatorRanking::of([]));
    }
}
