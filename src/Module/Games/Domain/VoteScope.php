<?php

declare(strict_types=1);

namespace App\Module\Games\Domain;

/**
 * Ce qu'un scrutin soumet au vote (MVP-23, doc/02-base-de-donnees.md §5).
 *
 * La phase de vote porte sa portée dans ses réglages : le samedi soir on élit
 * le meilleur jeu de duel, le dimanche celui d'équipe. Un jeu `both` est des
 * deux scrutins, et peut gagner les deux.
 *
 * Une portée absente ou inconnue ouvre le vote au catalogue entier. C'est le
 * choix le moins mauvais : un scrutin qui refuserait de s'ouvrir le dimanche
 * à 17 h coûterait plus qu'un scrutin trop large.
 */
enum VoteScope: string
{
    case DuelGames = 'duel_games';
    case TeamGames = 'team_games';
    case AllGames = 'all_games';

    /**
     * @param array<string, string> $settings les réglages de la phase de vote
     */
    public static function ofPhase(array $settings): self
    {
        return self::tryFrom($settings['scope'] ?? '') ?? self::AllGames;
    }

    /**
     * Les formats que ce scrutin admet. C'est cette liste que la requête du
     * catalogue reçoit : le mapping duel/both, team/both n'est écrit qu'ici,
     * et il vient de `GameFormat` lui-même.
     *
     * @return list<GameFormat>
     */
    public function formats(): array
    {
        return \array_values(\array_filter(
            GameFormat::cases(),
            fn (GameFormat $format): bool => match ($this) {
                self::DuelGames => $format->fitsDuel(),
                self::TeamGames => $format->fitsTeam(),
                self::AllGames => true,
            },
        ));
    }
}
