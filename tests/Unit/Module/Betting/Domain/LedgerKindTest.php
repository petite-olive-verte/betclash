<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\LedgerKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le sens d'un mouvement est porté par sa nature, pas par le code appelant :
 * une mise ne peut pas créditer, une cagnotte de départ ne peut pas débiter
 * (doc/02-base-de-donnees.md §7).
 */
final class LedgerKindTest extends TestCase
{
    /**
     * @return iterable<string, array{LedgerKind, int}>
     */
    public static function movements(): iterable
    {
        yield 'cagnotte de départ' => [LedgerKind::StartingTokens, 1];
        yield 'duel gagné' => [LedgerKind::DuelWon, 1];
        yield 'mise' => [LedgerKind::BetStake, -1];
        yield 'mise retirée' => [LedgerKind::BetWithdrawn, 1];
        yield 'gain de pari' => [LedgerKind::BetPayout, 1];
        yield 'remboursement' => [LedgerKind::BetRefund, 1];
        yield 'amorce de la maison' => [LedgerKind::HouseSeed, -1];
        yield 'pénalité' => [LedgerKind::PenaltyTokens, -1];
        yield 'ajustement manuel' => [LedgerKind::ManualAdjustment, 0];
        yield 'gain de pari repris' => [LedgerKind::PayoutClawback, -1];
        yield 'gain de terrain repris' => [LedgerKind::RewardClawback, -1];
    }

    #[DataProvider('movements')]
    #[TestDox('Chaque nature impose son signe')]
    public function testEveryKindImposesItsSign(LedgerKind $kind, int $sign): void
    {
        self::assertSame($sign, $kind->sign());
    }

    #[TestDox('Seuls les mouvements de la maison sont sans participant')]
    public function testOnlyHouseMovementsHaveNoParticipant(): void
    {
        $house = \array_values(\array_filter(
            LedgerKind::cases(),
            static fn (LedgerKind $kind): bool => $kind->isHouse(),
        ));

        self::assertSame(
            [LedgerKind::HouseSeed, LedgerKind::HouseBoost, LedgerKind::HouseRounding],
            $house,
        );
    }

    #[TestDox('Une reprise appartient au joueur, jamais à la maison')]
    public function testAClawbackBelongsToItsPlayer(): void
    {
        self::assertFalse(LedgerKind::PayoutClawback->isHouse());
        self::assertFalse(LedgerKind::RewardClawback->isHouse());
    }

    #[TestDox('La maison ne crédite jamais')]
    public function testTheHouseNeverCredits(): void
    {
        foreach (LedgerKind::cases() as $kind) {
            if ($kind->isHouse()) {
                self::assertSame(-1, $kind->sign(), $kind->value);
            }
        }
    }
}
