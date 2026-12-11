<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use Symfony\Component\Uid\Uuid;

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
     * sait déjà les distinguer par leur format — il ne lui manquait
     * que cette porte de sortie.
     *
     * @return list<CatalogueEntry>
     */
    public function forTeams(Event $event): array;

    /**
     * Le jeu qu'un joueur a apporté et que le catalogue a retenu, s'il y en a
     * un : un joueur n'en amène qu'un (#161). La page « Moi » le nomme sous le
     * pseudo (#187).
     */
    public function broughtBy(Participant $participant): ?CatalogueEntry;

    /**
     * Un jeu de la partie par son identifiant, quel que soit son statut : un
     * tour publié relit ses réglages (#276) au moment où il ouvre ses marchés.
     */
    public function find(Event $event, Uuid $gameId): ?CatalogueEntry;
}
