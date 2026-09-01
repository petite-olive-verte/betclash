<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Event;

/**
 * Où parier sur un duel, si tant est qu'on le puisse
 * (doc/01-architecture.md §3.4).
 *
 * C'est tout ce que Betting laisse lire de ses marchés à l'extérieur : leur
 * **adresse**, pas leur contenu. La grille du joueur en fait un lien ; les
 * cotes, elles, arriveront avec MVP-18 (#19).
 *
 * La demande est groupée, parce que la grille les demande tous d'un coup :
 * une requête pour vingt duels plutôt que vingt requêtes.
 */
interface MarketLocatorInterface
{
    /**
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     *
     * @return array<string, string> identifiant du duel => identifiant de son marché
     */
    public function marketsOfDuels(Event $event, array $duelIds): array;
}
