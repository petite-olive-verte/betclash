<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidIdempotencyKey;
use App\Module\Betting\Domain\IdempotencyKey;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * La clé d'idempotence : ce qui garantit qu'un mouvement rejoué n'écrit pas
 * deux fois dans le ledger (doc/02-base-de-donnees.md §7).
 */
final class IdempotencyKeyTest extends TestCase
{
    public function testLaCagnotteDeDepartEstNommeeParSonParticipant(): void
    {
        $participantId = Uuid::v7();

        $cle = IdempotencyKey::startingTokens($participantId);

        self::assertSame('starting_tokens:participant:'.$participantId->toRfc4122(), $cle->value);
    }

    public function testDeuxEntreesDuMemeParticipantPortentLaMemeCle(): void
    {
        $participantId = Uuid::v7();

        self::assertSame(
            IdempotencyKey::startingTokens($participantId)->value,
            IdempotencyKey::startingTokens($participantId)->value,
        );
    }

    public function testDeuxParticipantsNePartagentPasLeurCle(): void
    {
        self::assertNotSame(
            IdempotencyKey::startingTokens(Uuid::v7())->value,
            IdempotencyKey::startingTokens(Uuid::v7())->value,
        );
    }

    public function testUneCleTientDansLaColonne(): void
    {
        self::assertLessThanOrEqual(
            IdempotencyKey::LONGUEUR_MAX,
            \strlen(IdempotencyKey::startingTokens(Uuid::v7())->value),
        );
    }

    public function testUneCleTropLongueEstRefusee(): void
    {
        $this->expectException(InvalidIdempotencyKey::class);

        IdempotencyKey::fromString(\str_repeat('a', IdempotencyKey::LONGUEUR_MAX + 1));
    }

    public function testUneCleVideEstRefusee(): void
    {
        $this->expectException(InvalidIdempotencyKey::class);

        IdempotencyKey::fromString('  ');
    }
}
