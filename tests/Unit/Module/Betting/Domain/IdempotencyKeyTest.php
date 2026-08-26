<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidIdempotencyKey;
use App\Module\Betting\Domain\IdempotencyKey;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * La clé d'idempotence : ce qui garantit qu'un mouvement rejoué n'écrit pas
 * deux fois dans le ledger (doc/02-base-de-donnees.md §7).
 */
final class IdempotencyKeyTest extends TestCase
{
    #[TestDox('La cagnotte de départ est nommée par son participant')]
    public function testTheStartingWalletIsNamedAfterItsParticipant(): void
    {
        $participantId = Uuid::v7();

        $key = IdempotencyKey::startingTokens($participantId);

        self::assertSame('starting_tokens:participant:'.$participantId->toRfc4122(), $key->value);
    }

    #[TestDox('Deux entrées du même participant portent la même clé')]
    public function testTwoEntriesOfTheSameParticipantCarryTheSameKey(): void
    {
        $participantId = Uuid::v7();

        self::assertSame(
            IdempotencyKey::startingTokens($participantId)->value,
            IdempotencyKey::startingTokens($participantId)->value,
        );
    }

    #[TestDox('Deux participants ne partagent pas leur clé')]
    public function testTwoParticipantsDoNotShareTheirKey(): void
    {
        self::assertNotSame(
            IdempotencyKey::startingTokens(Uuid::v7())->value,
            IdempotencyKey::startingTokens(Uuid::v7())->value,
        );
    }

    #[TestDox('Une clé tient dans la colonne')]
    public function testAKeyFitsInTheColumn(): void
    {
        self::assertLessThanOrEqual(
            IdempotencyKey::LONGUEUR_MAX,
            \strlen(IdempotencyKey::startingTokens(Uuid::v7())->value),
        );
    }

    #[TestDox('Une clé trop longue est refusée')]
    public function testATooLongKeyIsRejected(): void
    {
        $this->expectException(InvalidIdempotencyKey::class);

        IdempotencyKey::fromString(\str_repeat('a', IdempotencyKey::LONGUEUR_MAX + 1));
    }

    #[TestDox('Une clé vide est refusée')]
    public function testAnEmptyKeyIsRejected(): void
    {
        $this->expectException(InvalidIdempotencyKey::class);

        IdempotencyKey::fromString('  ');
    }
}
