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
use PHPUnit\Framework\TestCase;

/**
 * Les invariants d'une écriture, refusés dès le constructeur : le trigger
 * PostgreSQL protège le passé, ces gardes protègent le présent
 * (doc/01-architecture.md §3.3).
 */
final class LedgerEntryTest extends TestCase
{
    public function testUnMouvementDeZeroJetonNaRienAEcrire(): void
    {
        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->evenement(),
            null,
            0,
            LedgerKind::HouseSeed,
            IdempotencyKey::fromString('house_seed:market:1'),
            'amorce',
        );
    }

    public function testUneCagnotteDeDepartNePeutPasDebiter(): void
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

    public function testUneMiseNePeutPasCrediter(): void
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

    public function testUnAjustementManuelVaDansLesDeuxSens(): void
    {
        $participant = $this->participant();

        $retrait = new LedgerEntry(
            $participant->getEvent(),
            $participant,
            -3,
            LedgerKind::ManualAdjustment,
            IdempotencyKey::fromString('manual:1'),
            'correction',
        );
        $ajout = new LedgerEntry(
            $participant->getEvent(),
            $participant,
            3,
            LedgerKind::ManualAdjustment,
            IdempotencyKey::fromString('manual:2'),
            'correction',
        );

        self::assertSame(-3, $retrait->getAmount());
        self::assertSame(3, $ajout->getAmount());
    }

    public function testUnMouvementDeLaMaisonNaPasDeParticipant(): void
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

    public function testUnMouvementDeJoueurExigeSonParticipant(): void
    {
        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->evenement(),
            null,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::fromString('starting_tokens:participant:x'),
            'cagnotte de départ',
        );
    }

    public function testUneEcritureResteDansLEvenementDeSonParticipant(): void
    {
        $participant = $this->participant();

        $this->expectException(InvalidLedgerEntry::class);

        new LedgerEntry(
            $this->evenement(),
            $participant,
            100,
            LedgerKind::StartingTokens,
            IdempotencyKey::startingTokens($participant->getId()),
            'cagnotte de départ',
        );
    }

    public function testUnMemoTropLongEstRefuse(): void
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

    private function evenement(): Event
    {
        return new Event(
            'Olympiade de l\'adresse',
            'Édition 2',
            'olympiade-2',
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::fromString('ABC234'),
        );
    }

    private function participant(): Participant
    {
        return new Participant(
            $this->evenement(),
            Nickname::fromString('Alice'),
            'renard',
            ParticipantRole::Player,
        );
    }
}
