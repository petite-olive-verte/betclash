<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidSloganVote;
use App\Module\Teams\Domain\SloganBallot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le bulletin du vote du slogan (#280) : complet, sans doublon, sans slogan
 * hors du scrutin, rempli depuis le haut.
 */
final class SloganBallotTest extends TestCase
{
    #[TestDox('Un bulletin classe trois slogans quand il y en a trois ou plus en lice')]
    public function testThreeSlogansWhenThreeOrMoreAreUpForVote(): void
    {
        self::assertSame(['c', 'a', 'b'], SloganBallot::of(['c', 'a', 'b'], ['a', 'b', 'c', 'd'])->teamIds);
    }

    #[TestDox('Avec deux slogans en lice, le bulletin en classe deux')]
    public function testFewerSlogansMakeAShorterBallot(): void
    {
        self::assertSame(['b', 'a'], SloganBallot::of(['b', 'a'], ['a', 'b'])->teamIds);
        self::assertSame(2, SloganBallot::expectedFor(2));
        self::assertSame(3, SloganBallot::expectedFor(5));
    }

    /**
     * @param array<int, string> $chosen
     * @param list<string>       $votable
     */
    #[DataProvider('refusedBallots')]
    #[TestDox('Un bulletin se refuse : $_dataName')]
    public function testARefusedBallot(array $chosen, array $votable, string $message): void
    {
        $this->expectException(InvalidSloganVote::class);
        $this->expectExceptionMessage($message);

        SloganBallot::of($chosen, $votable);
    }

    /**
     * @return iterable<string, array{array<int, string>, list<string>, string}>
     */
    public static function refusedBallots(): iterable
    {
        yield 'incomplet' => [['a', 'b'], ['a', 'b', 'c'], 'Classe les 3 slogans'];
        yield 'vide, pour un seul slogan en lice' => [[], ['a'], 'Choisis le slogan.'];
        yield 'en double' => [['a', 'a', 'b'], ['a', 'b', 'c'], 'deux places'];
        yield 'hors du scrutin' => [['a', 'b', 'd'], ['a', 'b', 'c'], 'pas à ce scrutin'];
        yield 'avec un trou' => [[1 => 'a', 2 => 'b'], ['a', 'b', 'c'], 'en partant du haut'];
        yield 'au-delà de trois' => [['a', 'b', 'c', 'd'], ['a', 'b', 'c', 'd'], 'Classe les 3 slogans'];
    }
}
