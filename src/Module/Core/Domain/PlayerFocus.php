<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

use App\Module\Duels\Contract\PlayerDuel;
use App\Module\Teams\Contract\PlayerTeamMatch;

/**
 * Ce qui prend la tête du téléphone (MVP-22,
 * doc/04-flow-utilisateurs.md §3.2).
 *
 * L'écran du joueur ne porte **qu'une** carte de tête. Le dimanche, le match
 * d'équipe la prend : ce qu'il chasse, c'est le verdict du duel de la veille,
 * que `Duels\Domain\DuelFocus` garde à l'écran faute de tour publié depuis. Un
 * duel annoncé ou en cours, lui, garde sa place — c'est le cas d'un duel
 * rejoué après annulation, et un joueur attendu à une table passe avant un
 * match qu'il regarde.
 *
 * La règle vit dans Core parce que c'est Core qui compose l'écran à partir des
 * contrats de deux modules, et nulle part ailleurs
 * (doc/01-architecture.md §3.4). `doc/04-flow-utilisateurs.md` §3.2 la nomme
 * `Core\Service\PlayerFocus` ; elle est pure et sans dépendance, elle rejoint
 * donc `Core\Domain`, où le dépôt range ses règles.
 */
final class PlayerFocus
{
    private function __construct()
    {
    }

    /** La carte « ton duel » garde-t-elle la tête de l'écran ? */
    public static function keepsDuel(?PlayerDuel $duel, ?PlayerTeamMatch $match): bool
    {
        if (!$duel instanceof PlayerDuel) {
            return false;
        }

        if (!$match instanceof PlayerTeamMatch) {
            return true;
        }

        return $duel->isLive();
    }
}
