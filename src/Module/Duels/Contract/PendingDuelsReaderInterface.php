<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use Symfony\Component\Uid\Uuid;

/**
 * Quels duels une phase laisserait tomber si on la fermait maintenant
 * (doc/01-architecture.md §3.4).
 *
 * Une seule lecture, et le strict nécessaire : leurs identifiants. Le desk en
 * tire le compte qu'il annonce, et de quoi demander à Betting combien de
 * marchés tomberaient avec eux — la cascade de clôture passant par les duels,
 * ce sont les mêmes. La phase n'est désignée que par son identifiant : Core ne
 * fait pas sortir d'entité de Duels, et Duels ne reçoit pas d'entité de Core
 * par cette porte.
 */
interface PendingDuelsReaderInterface
{
    /**
     * @return list<string> les identifiants des duels encore en suspens
     */
    public function pendingDuelIds(Uuid $phaseId): array;
}
