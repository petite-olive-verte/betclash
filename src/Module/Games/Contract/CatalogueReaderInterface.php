<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Games laisse lire aux autres modules : le catalogue retenu, pour un
 * format donné. Un module n'importe d'un autre que ses évènements et ses
 * contrats (doc/01-architecture.md §3.4) — Duels apparie sans jamais toucher
 * l'entité `Game`.
 */
interface CatalogueReaderInterface
{
    /**
     * Les jeux validés qui se jouent en duel, dans l'ordre du catalogue.
     *
     * @return list<CatalogueEntry>
     */
    public function forDuels(Event $event): array;

    /**
     * Les jeux validés qui se jouent en équipe, dans l'ordre du catalogue.
     *
     * Le desk y choisit le jeu de chaque tour d'équipes (#148). Le catalogue
     * sait déjà les distinguer — `format IN (team, both)` — il ne lui manquait
     * que cette porte de sortie.
     *
     * @return list<CatalogueEntry>
     */
    public function forTeams(Event $event): array;
}
