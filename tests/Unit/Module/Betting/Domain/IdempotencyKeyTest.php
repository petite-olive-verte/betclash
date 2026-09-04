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

    #[TestDox('La prime d\'un match d\'équipe nomme le match et le joueur payé')]
    public function testTheTeamMatchRewardNamesBothTheMatchAndThePaidPlayer(): void
    {
        $matchId = Uuid::v7();
        $participantId = Uuid::v7();

        $key = IdempotencyKey::teamMatchWon($matchId, $participantId);

        self::assertSame('tm_won:'.$matchId->toRfc4122().':'.$participantId->toRfc4122(), $key->value);
    }

    #[TestDox('Deux membres de l\'équipe gagnante ne partagent pas leur clé')]
    public function testTwoMembersOfTheWinningTeamDoNotShareTheirKey(): void
    {
        $matchId = Uuid::v7();

        self::assertNotSame(
            IdempotencyKey::teamMatchWon($matchId, Uuid::v7())->value,
            IdempotencyKey::teamMatchWon($matchId, Uuid::v7())->value,
        );
    }

    /**
     * Elle porte **deux** identifiants et frôle donc la largeur de la
     * colonne. doc/03-flow-partie.md §6 en prescrivait une troisième fois plus
     * longue (`reward:team_match:{id}:participant:{id}`, 103 caractères) que
     * le `varchar(80)` de doc/02-base-de-donnees.md §7 ne peut pas porter ;
     * on a raccourci la clé plutôt qu'élargir la colonne, comme
     * `settlement()` l'avait déjà fait avant elle.
     *
     * Ce test existe pour qu'un préfixe rallongé casse ici, en rouge, plutôt
     * qu'au moment de payer six joueurs devant la salle.
     */
    #[TestDox('La prime d\'un match d\'équipe tient dans la colonne, et de justesse')]
    public function testTheTeamMatchRewardKeyFitsInTheColumn(): void
    {
        // La longueur **exacte**, et non « au plus 80 » : `fromString()` lève
        // déjà au-delà, et une borne haute ne pourrait donc jamais échouer.
        // Ce qu'on fige, c'est que la clé remplit la colonne au caractère
        // près — la rallonger d'un seul cassera ici, en rouge.
        self::assertSame(
            IdempotencyKey::LONGUEUR_MAX,
            \strlen(IdempotencyKey::teamMatchWon(Uuid::v7(), Uuid::v7())->value),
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
