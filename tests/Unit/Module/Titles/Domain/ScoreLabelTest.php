<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Titles\Domain;

use App\Module\Titles\Domain\ScoreLabel;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Un score mis en mots pour la cérémonie : ce que la salle lit sous une place,
 * figé avec le titre.
 */
final class ScoreLabelTest extends TestCase
{
    #[TestDox('Des points : zéro et un au singulier, la case du tableau les abrège')]
    public function testPointsAreSingularAtZeroAndOneAndShortInTheTable(): void
    {
        self::assertSame('0 point', ScoreLabel::points(0));
        self::assertSame('1 point', ScoreLabel::points(1));
        self::assertSame('14 points', ScoreLabel::points(14));
        self::assertSame('0 pt', ScoreLabel::points(0, short: true));
        self::assertSame('14 pts', ScoreLabel::points(14, short: true));
    }

    #[TestDox('Des jetons nets : signés, sauf zéro, et singuliers jusqu\'à un')]
    public function testNetTokensAreSignedExceptZero(): void
    {
        self::assertSame('+120 jetons', ScoreLabel::tokens(120));
        self::assertSame('+1 jeton', ScoreLabel::tokens(1));
        self::assertSame('0 jeton', ScoreLabel::tokens(0));
        self::assertSame('-1 jeton', ScoreLabel::tokens(-1));
        self::assertSame('-20 jetons', ScoreLabel::tokens(-20));
    }

    #[TestDox('Des points de vote, en toutes lettres ou abrégés')]
    public function testVotePoints(): void
    {
        self::assertSame('8 points de vote', ScoreLabel::votes(8));
        self::assertSame('1 point de vote', ScoreLabel::votes(1));
        self::assertSame('8 pts de vote', ScoreLabel::votes(8, short: true));
        self::assertSame('0 pt de vote', ScoreLabel::votes(0, short: true));
    }
}
