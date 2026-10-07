<?php

declare(strict_types=1);

namespace App\Module\Titles\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que la cérémonie donne à lire au reste de l'application (MVP-24).
 *
 * C'est la seule porte : `Core` compose l'écran maître et le desk à partir
 * d'ici, sans jamais toucher aux entités du module
 * (doc/01-architecture.md §3.4).
 */
interface CeremonyReaderInterface
{
    /**
     * Les titres de l'édition, dans l'ordre de révélation. Vide tant que la
     * cérémonie n'a pas été ouverte.
     *
     * @return list<DecoratedTitle>
     */
    public function titles(Event $event): array;

    /**
     * Le prochain titre à découvrir, ou `null` si tout est révélé — ou si rien
     * n'est encore calculé.
     */
    public function next(Event $event): ?DecoratedTitle;

    /**
     * Le titre sous les projecteurs : le dernier découvert. `null` avant la
     * première révélation.
     */
    public function current(Event $event): ?DecoratedTitle;

    /**
     * Le palmarès qui reste au mur : les titres déjà décernés, celui sous les
     * projecteurs excepté (récit 9 — se souvenir de qui a eu quoi).
     *
     * @return list<DecoratedTitle>
     */
    public function alreadyAwarded(Event $event): array;

    /** Combien de titres restent à découvrir, pour le desk. */
    public function left(Event $event): int;

    /**
     * Le titre Meilleur créateur est-il encore un secret ? Vrai tant qu'il
     * attend sa révélation, et tant que la cérémonie n'est pas calculée — il
     * peut encore venir. Une cérémonie calculée sans lui n'a rien à taire.
     *
     * Le classement des créateurs s'en sert (#255) : avec un jeu par joueur,
     * son premier est le parrain du jeu élu, que seul ce titre doit révéler.
     */
    public function withholdsTheBestCreator(Event $event): bool;
}
