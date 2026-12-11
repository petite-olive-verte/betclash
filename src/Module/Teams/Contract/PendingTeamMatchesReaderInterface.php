<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Quels matchs d'équipe une phase laisserait tomber si on la fermait
 * maintenant (doc/01-architecture.md §3.4).
 *
 * Le pendant exact de `Duels\Contract\PendingDuelsReaderInterface`, et il sert
 * la même chose : le desk en tire le compte qu'il annonce, et de quoi demander
 * à Betting combien de marchés tomberaient avec eux. La phase n'est désignée
 * que par son identifiant — Core ne fait pas sortir d'entité de Teams, et
 * Teams ne reçoit pas d'entité de Core par cette porte.
 */
interface PendingTeamMatchesReaderInterface
{
    /**
     * @return list<string> les identifiants des matchs encore en suspens
     */
    public function pendingTeamMatchIds(Uuid $phaseId): array;

    /**
     * @return list<string> les identifiants des batailles qui attendent leur survivant (#278) : elles n'ont pas de marché
     */
    public function pendingTeamBattleIds(Uuid $phaseId): array;
}
