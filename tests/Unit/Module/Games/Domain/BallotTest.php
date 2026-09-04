<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Games\Domain;

use App\Module\Games\Domain\Ballot;
use App\Module\Games\Domain\Exception\InvalidBallot;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le bulletin d'un votant (MVP-23, doc/03-flow-partie.md §7).
 *
 * Trois jeux au plus, classés ; le premier vaut 3 points, le deuxième 2, le
 * troisième 1. Ce qui tient à la base — l'interdiction de son propre jeu, la
 * portée du scrutin — se vérifie par le service (`CastVoteTest`).
 */
final class BallotTest extends TestCase
{
    #[TestDox('Le premier jeu vaut 3 points, le deuxième 2, le troisième 1')]
    public function testTheFirstGameIsWorthThreePointsTheSecondTwoTheThirdOne(): void
    {
        $entries = Ballot::of(['curling', 'molkky', 'palet'])->entries();

        self::assertSame(['curling', 'molkky', 'palet'], \array_map(static fn ($entry) => $entry->gameId, $entries));
        self::assertSame([1, 2, 3], \array_map(static fn ($entry) => $entry->rank, $entries));
        self::assertSame([3, 2, 1], \array_map(static fn ($entry) => $entry->points, $entries));
    }

    #[TestDox("Un bulletin d'un seul jeu vaut : le catalogue est parfois court")]
    public function testABallotOfASingleGameStands(): void
    {
        $entries = Ballot::of(['curling'])->entries();

        self::assertCount(1, $entries);
        self::assertSame(3, $entries[0]->points);
    }

    #[TestDox('Un bulletin vide est refusé : il n\'y a rien à enregistrer')]
    public function testAnEmptyBallotIsRefused(): void
    {
        $this->expectException(InvalidBallot::class);

        Ballot::of([]);
    }

    #[TestDox('Un quatrième jeu est refusé : le barème ne va pas plus loin')]
    public function testAFourthGameIsRefused(): void
    {
        $this->expectException(InvalidBallot::class);

        Ballot::of(['curling', 'molkky', 'palet', 'anneaux']);
    }

    #[TestDox('Le même jeu deux fois est refusé : on ne se donne pas 5 points')]
    public function testTheSameGameTwiceIsRefused(): void
    {
        $this->expectException(InvalidBallot::class);

        Ballot::of(['curling', 'curling']);
    }

    #[TestDox('Les emplacements laissés vides ne décalent pas le barème du bas')]
    public function testTheSlotsLeftEmptyDoNotShiftTheLowerScale(): void
    {
        $entries = Ballot::of(['curling', 'molkky'])->entries();

        self::assertSame([3, 2], \array_map(static fn ($entry) => $entry->points, $entries));
    }

    #[TestDox('Un emplacement du haut laissé vide est refusé : le jeu du bas ne remonte pas')]
    public function testASlotLeftEmptyAtTheTopIsRefused(): void
    {
        $this->expectException(InvalidBallot::class);

        // Le troisième emplacement seul : il vaut 1 point, et le combler lui
        // en donnerait 3.
        Ballot::of([2 => 'curling']);
    }
}
