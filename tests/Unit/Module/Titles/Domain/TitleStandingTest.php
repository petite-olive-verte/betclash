<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Titles\Domain;

use App\Module\Titles\Domain\TitleStanding;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * La ligne figée d'un titre, telle qu'elle va et revient de sa colonne jsonb
 * (MVP-24, #227).
 */
final class TitleStandingTest extends TestCase
{
    #[TestDox('Une ligne revient de la base avec ses membres, son bilan et son jeu')]
    public function testARowComesBackFromTheDatabaseWithItsMembersRecordAndGame(): void
    {
        $row = new TitleStanding(
            1,
            'Équipe Alice',
            '9 points',
            teamId: 'team-1',
            members: [['name' => 'Alice', 'avatar' => 'renard', 'captain' => true]],
            record: '3 matchs gagnés sur 3',
            game: 'Curling de table',
        );

        self::assertEquals($row, TitleStanding::fromArray($row->toArray()));
    }

    #[TestDox('Une ligne figée avant les écrans de victoire se relit sans membres, ni bilan, ni jeu')]
    public function testARowFrozenBeforeTheVictoryScreensReadsWithoutMembersRecordOrGame(): void
    {
        $row = TitleStanding::fromArray([
            'rank' => 1,
            'name' => 'Équipe Alice',
            'detail' => '9 points',
            'participantId' => null,
            'teamId' => 'team-1',
            'avatar' => null,
        ]);

        self::assertSame([], $row->members);
        self::assertNull($row->record);
        self::assertNull($row->game);
    }
}
