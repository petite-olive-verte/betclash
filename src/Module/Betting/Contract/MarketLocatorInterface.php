<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Event;

/**
 * Où parier sur un duel, si tant est qu'on le puisse
 * (doc/01-architecture.md §3.4).
 *
 * Deux lectures, et deux seulement. L'**adresse** d'un marché, dont la grille
 * du joueur fait un lien ; et son **instantané**, que l'écran maître projette
 * — cotes, parts, cagnotte, cinq dernières mises. Ni l'une ni l'autre ne fait
 * sortir une entité de Betting.
 *
 * Les deux demandes sont groupées, parce que la grille les demande toutes
 * d'un coup : une requête pour vingt duels plutôt que vingt requêtes.
 */
interface MarketLocatorInterface
{
    /**
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     *
     * @return array<string, string> identifiant du duel => identifiant de son marché
     */
    public function marketsOfDuels(Event $event, array $duelIds): array;

    /**
     * L'état complet des marchés de ces duels, pour l'écran maître (MVP-18).
     *
     * Un duel sans marché — un exempt — n'a pas d'entrée : le mur n'affiche
     * alors ni cote, ni barre, ni bandeau, plutôt qu'un zéro qui ressemble à
     * une cote.
     *
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     *
     * @return array<string, MarketSnapshot> identifiant du duel => l'état de son marché
     */
    public function snapshotsOfDuels(Event $event, array $duelIds): array;
}
