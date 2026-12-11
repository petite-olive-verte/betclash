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

    /**
     * La prime du vainqueur d'un match d'équipe, **une par membre** : c'est
     * le couple (match, joueur) qui la nomme, et rien d'autre ne peut le
     * faire — ni l'un ni l'autre ne se déduit de son voisin.
     *
     * D'où le préfixe télégraphique. doc/03-flow-partie.md §6 prescrivait
     * `reward:team_match:{id}:participant:{id}`, soit 103 caractères, quand
     * doc/02-base-de-donnees.md §7 fixe la colonne à 80. Les deux documents ne
     * peuvent pas être vrais ensemble, et le dépôt a déjà arbitré ce conflit
     * dans ce sens : le même §7 donne `settle:market:{id}:bet:{id}` en exemple
     * (91 caractères) là où `settlement()` écrit `settle:bet:{id}`. On
     * raccourcit la clé, on n'élargit pas la colonne.
     *
     * Les 80 caractères sont donc pleins, au caractère près, et un test le
     * fige : rallonger ce préfixe casserait un règlement en pleine salle.
     */
    public static function teamMatchWon(Uuid $teamMatchId, Uuid $participantId): self
    {
        return self::fromString('tm_won:'.$teamMatchId->toRfc4122().':'.$participantId->toRfc4122());
    }

    /** La prime d'une bataille gagnée (#278) : une par joueur de l'équipe du survivant. */
    public static function teamBattleWon(Uuid $teamBattleId, Uuid $participantId): self
    {
        return self::fromString('tb_won:'.$teamBattleId->toRfc4122().':'.$participantId->toRfc4122());
    }

    /**
     * La prime du meilleur jeu, **une par scrutin** : c'est la phase qui la
     * nomme, et non le jeu. Un parrain peut être élu au samedi soir puis au
     * dimanche, pour un jeu et son jumeau d'équipe (#149), et c'est la phase
     * qui distingue les deux primes (MVP-23).
     */
    public static function bestGame(Uuid $phaseId): self
    {
        return self::fromString('best_game:phase:'.$phaseId->toRfc4122());
    }

    /** La prime du parrain à la validation de son jeu : une fois par jeu. */
    public static function gameApproved(Uuid $gameId): self
    {
        return self::fromString('game_approved:game:'.$gameId->toRfc4122());
    }

    /**
     * Les jetons qu'une sanction retire. La clé nomme la **sanction**, pas le
     * sanctionné : deux pénalités sur le même joueur sont deux gestes du
     * commissaire, et une clé par joueur avalerait la seconde en silence.
     */
    public static function penalty(Uuid $penaltyId): self
    {
        return self::fromString('penalty:'.$penaltyId->toRfc4122());
    }

    /**
     * L'ajustement manuel du commissaire. Sa clé nomme l'écriture elle-même :
     * il n'y a rien d'autre à quoi la rattacher, et deux ajustements de suite
     * sont deux décisions distinctes.
     */
    public static function manualAdjustment(Uuid $entryId): self
    {
        return self::fromString('adjust:'.$entryId->toRfc4122());
    }

    /**
     * La reprise du gain d'une mise, à l'annulation d'un duel déjà réglé.
     * Déterministe : relancer la commande de secours ne reprend pas deux fois
     * (doc/06-paris-et-cotes.md §7, MVP-26).
     */
    public static function payoutClawback(Uuid $betId): self
    {
        return self::fromString('payout_clawback:bet:'.$betId->toRfc4122());
    }

    /** La reprise du gain de terrain du vainqueur, pour le même duel annulé. */
    public static function rewardClawback(Uuid $duelId): self
    {
        return self::fromString('reward_clawback:duel:'.$duelId->toRfc4122());
    }

    /** Les jetons que la maison ajoute pour couvrir les arrondis d'un règlement. */
    public static function houseRounding(Uuid $marketId): self
    {
        return self::fromString('house_rounding:market:'.$marketId->toRfc4122());
    }
}
