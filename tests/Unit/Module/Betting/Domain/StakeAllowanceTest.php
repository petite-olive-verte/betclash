<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidBet;
use App\Module\Betting\Domain\StakeAllowance;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le plafond de mise d'un joueur sur un marché (doc/06-paris-et-cotes.md §5,
 * doc/10-securite.md).
 *
 * Tout le calcul tient ici, sans base : c'est lui qui empêche de contourner
 * les 20 % en misant quatre fois.
 */
final class StakeAllowanceTest extends TestCase
{
    #[TestDox('Le plafond est une part du solde de référence')]
    public function testTheCapIsAShareOfTheReferenceBalance(): void
    {
        $allowance = StakeAllowance::fromBalance(100, 0, 0.20);

        self::assertSame(100, $allowance->reference());
        self::assertSame(20, $allowance->cap());
        self::assertSame(20, $allowance->remaining());
    }

    #[TestDox('Fractionner ne desserre pas le plafond')]
    public function testSplittingDoesNotLoosenTheCap(): void
    {
        // Le joueur a misé 5, puis 5, puis 5 : son solde est descendu à 85,
        // mais le solde de référence — celui d'avant le marché — vaut
        // toujours 100. Il ne lui reste que 5 à poser.
        $allowance = StakeAllowance::fromBalance(85, 15, 0.20);

        self::assertSame(100, $allowance->reference());
        self::assertSame(20, $allowance->cap());
        self::assertSame(5, $allowance->remaining());
        self::assertTrue($allowance->allows(5));
        self::assertFalse($allowance->allows(6));
    }

    #[TestDox('Le plafond atteint ne laisse plus rien à miser')]
    public function testAReachedCapLeavesNothingToStake(): void
    {
        $allowance = StakeAllowance::fromBalance(80, 20, 0.20);

        self::assertSame(0, $allowance->remaining());
        self::assertFalse($allowance->allows(1));
    }

    #[TestDox("Ce qui reste à miser ne dépasse jamais ce qu'on a en poche")]
    public function testWhatIsLeftToStakeNeverExceedsWhatIsInThePocket(): void
    {
        // Le plafond étant une part du solde de référence, il tient toujours
        // dans le solde — quelle que soit la part déjà engagée.
        foreach ([[100, 0], [3, 0], [0, 20], [12, 8], [1, 99]] as [$balance, $staked]) {
            self::assertLessThanOrEqual(
                $balance,
                StakeAllowance::fromBalance($balance, $staked, 0.20)->remaining(),
            );
        }
    }

    #[TestDox('Un solde négatif ferme le guichet')]
    public function testANegativeBalanceClosesTheCounter(): void
    {
        // Une annulation après règlement peut reprendre plus que le solde
        // (doc/06-paris-et-cotes.md §7) : on ne mise plus tant qu'on est dans
        // le rouge.
        $allowance = StakeAllowance::fromBalance(-12, 0, 0.20);

        self::assertSame(0, $allowance->cap());
        self::assertSame(0, $allowance->remaining());
        self::assertFalse($allowance->allows(1));
    }

    #[TestDox('Le plafond est arrondi au jeton inférieur')]
    public function testTheCapIsRoundedDownToTheToken(): void
    {
        // 37 × 0,20 = 7,4 : on ne mise pas quatre dixièmes de jeton.
        self::assertSame(7, StakeAllowance::fromBalance(37, 0, 0.20)->cap());

        // Le calcul passe par des entiers, jamais par le produit d'un
        // flottant : `floor(3000 × 0.009)` rend 26 là où la part vaut 27.
        self::assertSame(27, StakeAllowance::fromBalance(3000, 0, 0.009)->cap());
    }

    #[TestDox("Miser zéro ou moins n'est pas miser")]
    public function testStakingZeroOrLessIsNotStaking(): void
    {
        $allowance = StakeAllowance::fromBalance(100, 0, 0.20);

        self::assertFalse($allowance->allows(0));
        self::assertFalse($allowance->allows(-5));
    }

    #[TestDox("Un plafond hors de ]0, 1] n'a pas de sens")]
    public function testACapOutsideTheUnitRangeMakesNoSense(): void
    {
        $this->expectException(InvalidBet::class);

        StakeAllowance::fromBalance(100, 0, 1.5);
    }

    #[TestDox('Une mise déjà posée ne peut pas être négative')]
    public function testAnAlreadyPlacedStakeCannotBeNegative(): void
    {
        $this->expectException(InvalidBet::class);

        StakeAllowance::fromBalance(100, -10, 0.20);
    }
}
