<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

/**
 * Une équipe telle que les autres modules la lisent (MVP-20).
 *
 * Plate à dessein : les entités restent chez Teams, et seul ce qui s'affiche
 * en sort. Un module n'importe d'un autre que ses évènements et ses contrats
 * (doc/01-architecture.md §3.4) — c'est la règle qu'illustre déjà
 * `Duels\Contract\RankedPlayer`.
 *
 * Le capitaine et le rang y figurent nommément, et pas seulement en creux
 * dans l'ordre de la liste et le drapeau d'un membre : un lecteur qui range
 * les colonnes ou qui apparie les équipes ne doit pas avoir à déduire d'une
 * position ce que la donnée sait dire. Le capitaine reste porté même quand il
 * a quitté sa propre équipe — le nom de l'équipe, lui, ne bouge pas. Une
 * équipe nommée n'en a pas : `null` (#283).
 */
final readonly class ComposedTeam
{
    /**
     * @param list<TeamPlayer> $members capitaine en tête, s'il en est encore
     */
    public function __construct(
        public string $teamId,
        public string $name,
        public ?string $captainId,
        public int $seed,
        public array $members,
    ) {
    }
}
