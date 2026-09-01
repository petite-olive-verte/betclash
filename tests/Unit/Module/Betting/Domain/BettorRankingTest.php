<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\BettorRanking;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le rangement du classement des parieurs (MVP-17).
 *
 * Ce qui se vérifie ici est ce qui ne tient pas à la base : l'ordre, les ex
 * æquo et le départage. Qui figure au classement dépend du livre de comptes,
 * et se vérifie par la route (`tests/Functional/PlayerRankingTest.php`).
 */
final class BettorRankingTest extends TestCase
{
    #[TestDox('Le meilleur net passe en tête')]
    public function testTheBestNetComesFirst(): void
    {
        $rows = BettorRanking::of(['alice' => -5, 'bob' => 19, 'chloe' => 3]);

        self::assertSame(['bob', 'chloe', 'alice'], \array_map(static fn ($row) => $row->participantId, $rows));
        self::assertSame([1, 2, 3], \array_map(static fn ($row) => $row->rank, $rows));
    }

    #[TestDox('Le net de chaque parieur est reporté tel quel')]
    public function testEachBettorsNetIsCarriedAsIs(): void
    {
        $rows = BettorRanking::of(['alice' => -5, 'bob' => 19]);

        self::assertSame(19, $rows[0]->net);
        self::assertSame(-5, $rows[1]->net);
    }

    #[TestDox('Deux parieurs à égalité partagent leur rang, et le suivant reprend le compte')]
    public function testTwoTiedBettorsShareTheirRankAndTheNextResumesTheCount(): void
    {
        $rows = BettorRanking::of(['alice' => 10, 'bob' => 10, 'chloe' => 4, 'dan' => 10]);

        self::assertSame([1, 1, 1, 4], \array_map(static fn ($row) => $row->rank, $rows));
        self::assertSame('chloe', $rows[3]->participantId);
    }

    #[TestDox("À net égal, l'ordre suit l'identifiant : le classement sort deux fois pareil")]
    public function testAtEqualNetTheOrderFollowsTheIdentifier(): void
    {
        $first = BettorRanking::of(['zoe' => 10, 'alice' => 10]);
        $second = BettorRanking::of(['alice' => 10, 'zoe' => 10]);

        self::assertSame(['alice', 'zoe'], \array_map(static fn ($row) => $row->participantId, $first));
        self::assertEquals($first, $second);
    }

    #[TestDox("Personne n'a parié : le classement est vide, et ce n'est pas une erreur")]
    public function testNobodyHasBetTheRankingIsEmpty(): void
    {
        self::assertSame([], BettorRanking::of([]));
    }
}
