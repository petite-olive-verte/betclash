<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain;

/**
 * La nature d'un mouvement de jetons (doc/02-base-de-donnees.md §7). Elle
 * porte le sens du montant : le code appelant écrit `-$mise`, il ne choisit
 * pas si une mise débite.
 *
 * Le MVP n'en produit que quelques-unes pour l'instant ; la liste entière est
 * là parce qu'elle fige le vocabulaire du livre de comptes, et qu'une valeur
 * ajoutée après coup demanderait une migration.
 */
enum LedgerKind: string
{
    case StartingTokens = 'starting_tokens';
    case DuelWon = 'duel_won';
    case TeamMatchWon = 'team_match_won';
    case GameApproved = 'game_approved';
    case BestGame = 'best_game';
    case BetStake = 'bet_stake';
    case BetWithdrawn = 'bet_withdrawn';
    case BetPayout = 'bet_payout';
    case BetRefund = 'bet_refund';
    case HouseSeed = 'house_seed';
    case HouseBoost = 'house_boost';
    case HouseRounding = 'house_rounding';
    case PenaltyTokens = 'penalty_tokens';
    case ManualAdjustment = 'manual_adjustment';

    /**
     * `1` crédit, `-1` débit, `0` les deux sens — seul l'ajustement manuel du
     * commissaire a ce privilège, et il exige un motif.
     */
    public function sign(): int
    {
        return match ($this) {
            self::StartingTokens, self::DuelWon, self::TeamMatchWon, self::GameApproved,
            self::BestGame, self::BetWithdrawn, self::BetPayout, self::BetRefund => 1,
            self::BetStake, self::HouseSeed, self::HouseBoost,
            self::HouseRounding, self::PenaltyTokens => -1,
            self::ManualAdjustment => 0,
        };
    }

    /**
     * La maison apporte des jetons — amorce, boost, centimes d'arrondi — et
     * n'en prend jamais. Ses écritures n'ont pas de participant.
     */
    public function isHouse(): bool
    {
        return match ($this) {
            self::HouseSeed, self::HouseBoost, self::HouseRounding => true,
            default => false,
        };
    }
}
