<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidLedgerEntry;
use App\Module\Betting\Domain\IdempotencyKey;
use App\Module\Betting\Domain\LedgerKind;
use App\Module\Betting\Entity\LedgerEntry;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les invariants d'une écriture, refusés dès le constructeur : le trigger
 * PostgreSQL protège le passé, ces gardes protègent le présent
 * (doc/01-architecture.md §3.3).
 */
final class LedgerEntryTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox("Un mouvement de zéro jeton n'a rien à écrire")]
    public function testAZeroTokenMovementHasNothingToWrite(): void
    {
        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->event(),
            null,
            0,
            LedgerKind::HouseSeed,
            IdempotencyKey::fromString('house_seed:market:1'),
            'amorce',
        );
    }

    #[TestDox('Une cagnotte de départ ne peut pas débiter')]
    public function testAStartingWalletCannotDebit(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $participant->getEvent(),
            $participant,
            -100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            'cagnotte de départ',
        );
    }

    #[TestDox('Une mise ne peut pas créditer')]
    public function testABetCannotCredit(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $participant->getEvent(),
            $participant,
            10,
            LedgerKind::BetStake,
            IdempotencyKey::fromString('stake:bet:1'),
            'mise',
        );
    }

    #[TestDox('Un ajustement manuel va dans les deux sens')]
    public function testAManualAdjustmentGoesBothWays(): void
    {
        $participant = $this->participant();

        $withdrawal = new LedgerEntry(
            $participant->getEvent(),
            $participant,
            -3,
            LedgerKind::ManualAdjustment,
            IdempotencyKey::fromString('manual:1'),
            'correction',
        );
        $added = new LedgerEntry(
            $participant->getEvent(),
            $participant,
            3,
            LedgerKind::ManualAdjustment,
            IdempotencyKey::fromString('manual:2'),
            'correction',
        );

        self::assertSame(-3, $withdrawal->getAmount());
        self::assertSame(3, $added->getAmount());
    }

    #[TestDox("Un mouvement de la maison n'a pas de participant")]
    public function testAHouseMovementHasNoParticipant(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $participant->getEvent(),
            $participant,
            -5,
            LedgerKind::HouseSeed,
            IdempotencyKey::fromString('house_seed:market:1'),
            'amorce',
        );
    }

    #[TestDox('Un mouvement de joueur exige son participant')]
    public function testAPlayerMovementRequiresItsParticipant(): void
    {
        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->event(),
            null,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::fromString('starting_tokens:participant:x'),
            'cagnotte de départ',
        );
    }

    #[TestDox("Une écriture reste dans l'évènement de son participant")]
    public function testAnEntryStaysInItsParticipantsEvent(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->event(),
            $participant,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            'cagnotte de départ',
        );
    }

    #[TestDox('Un mémo trop long est refusé')]
    public function testATooLongMemoIsRejected(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $participant->getEvent(),
            $participant,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            \str_repeat('a', 121),
        );
    }

    private function event(): Event
    {
        return new Event(
            'Olympiade de l\'adresse',
            'Édition 2',
            'olympiade-2',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ABC234'),
            self::theEditionRules(),
        );
    }

    private function participant(): Participant
    {
        return new Participant(
            $this->event(),
            Nickname::fromString('Alice'),
            'renard',
            ParticipantRole::Player,
        );
    }
}
