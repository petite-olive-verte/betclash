<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

use App\Module\Betting\Domain\Exception\InvalidIdempotencyKey;
use Symfony\Component\Uid\Uuid;

/**
 * Le nom d'un mouvement, unique dans tout le livre de comptes : c'est lui qui
 * fait qu'un handler rejoué — un message repassé, un bouton tapé deux fois —
 * n'écrit pas deux fois (doc/02-base-de-donnees.md §7).
 *
 * La forme est « quoi:sur_quoi:identifiant », lisible dans un `psql` le
 * dimanche matin.
 */
final readonly class IdempotencyKey
{
    /** La largeur de la colonne : une clé qui déborde serait tronquée, donc fausse. */
    public const int LONGUEUR_MAX = 80;

    private function __construct(public string $value)
    {
    }

    public static function fromString(string $raw): self
    {
        $value = \trim($raw);

        if ('' === $value) {
            throw new InvalidIdempotencyKey('Une écriture du ledger a besoin d\'une clé d\'idempotence.');
        }

        if (\strlen($value) > self::LONGUEUR_MAX) {
            throw new InvalidIdempotencyKey(\sprintf('La clé d\'idempotence dépasse %d caractères : « %s ».', self::LONGUEUR_MAX, $value));
        }

        return new self($value);
    }

    public static function startingTokens(Uuid $participantId): self
    {
        return self::fromString('starting_tokens:participant:'.$participantId->toRfc4122());
    }

    /** L'amorce de la maison, posée une fois par camp à l'ouverture du marché. */
    public static function houseSeed(Uuid $outcomeId): self
    {
        return self::fromString('house_seed:outcome:'.$outcomeId->toRfc4122());
    }

    /** Le débit d'une mise, à la pose. */
    public static function stake(Uuid $betId): self
    {
        return self::fromString('stake:bet:'.$betId->toRfc4122());
    }

    /** Le crédit d'une mise reprise avant le coup d'envoi. */
    public static function withdrawal(Uuid $betId): self
    {
        return self::fromString('withdraw:bet:'.$betId->toRfc4122());
    }

    /** Le gain d'une mise : une seule écriture, quel que soit le nombre de rejeux. */
    public static function settlement(Uuid $betId): self
    {
        return self::fromString('settle:bet:'.$betId->toRfc4122());
    }

    /** Le remboursement d'une mise, à l'annulation du marché. */
    public static function refund(Uuid $betId): self
    {
        return self::fromString('refund:bet:'.$betId->toRfc4122());
    }

    /** Le gain de terrain du vainqueur d'un duel : une fois par duel, pas par manche. */
    public static function duelWon(Uuid $duelId): self
    {
        return self::fromString('duel_won:duel:'.$duelId->toRfc4122());
    }

    /** Les jetons que la maison ajoute pour couvrir les arrondis d'un règlement. */
    public static function houseRounding(Uuid $marketId): self
    {
        return self::fromString('house_rounding:market:'.$marketId->toRfc4122());
    }
}
