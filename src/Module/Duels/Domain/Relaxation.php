<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Les contraintes que l'appariement s'autorise à relâcher quand le catalogue
 * ne suffit plus (doc/08-appariement-suisse.md §4), dans l'ordre où il les
 * relâche. Jamais en silence : chaque duel porte les siennes, et le
 * commissaire les lit avant de publier le tour.
 */
enum Relaxation: string
{
    case GamePlayedByOne = 'game_played_by_one';
    case GamePlayedByBoth = 'game_played_by_both';
    case Rematch = 'rematch';

    /** Le rang dans l'échelle : on relâche du moins gênant au plus gênant. */
    public function rung(): int
    {
        return match ($this) {
            self::GamePlayedByOne => 1,
            self::GamePlayedByBoth => 2,
            self::Rematch => 3,
        };
    }

    /** Ce que le commissaire lit sur l'écran de génération, au pluriel du nombre de duels. */
    public function label(int $duels): string
    {
        return match ($this) {
            self::GamePlayedByOne => \sprintf('%d duel%s sur un jeu déjà joué par l\'un des deux', $duels, $duels > 1 ? 's' : ''),
            self::GamePlayedByBoth => \sprintf('%d duel%s sur un jeu déjà joué par les deux', $duels, $duels > 1 ? 's' : ''),
            self::Rematch => \sprintf('%d duel%s entre joueurs qui se sont déjà rencontrés', $duels, $duels > 1 ? 's' : ''),
        };
    }
}
