<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Le mode d'une partie (#298), choisi à sa création : il dit de quelle
 * soirée elle part.
 *
 * L'Olympiade est le format d'origine, duels puis matchs d'équipe. Les Jeux
 * de Noël Lyve sont la soirée de la formation Lyve-in (épique #275) : des
 * slogans, trois jeux d'équipe, le vote du slogan, et aucun duel.
 *
 * Le mode règle le départ — programme, catalogue, titres — et les mots de
 * l'assistant. Ce que fait la partie ensuite se lit toujours sur son
 * programme (`Event::hasPhase()`), pas sur son mode : l'organisateur peut
 * encore le modifier.
 */
enum EventMode: string
{
    case Olympiade = 'olympiade';
    case ChristmasLyve = 'christmas_lyve';

    /** Les Jeux de Noël Lyve : l'assistant en prend ses mots et ses choix ; les écrans suivent le programme (ADR-065). */
    public function isChristmas(): bool
    {
        return self::ChristmasLyve === $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::Olympiade => 'Olympiade',
            self::ChristmasLyve => 'Jeux de Noël Lyve',
        };
    }

    /** Ce que le mode met dans la partie, en une phrase, sous son nom. */
    public function detail(): string
    {
        return match ($this) {
            self::Olympiade => 'Des duels en 1v1, puis des matchs d\'équipe tirés au draft. Les joueurs proposent les jeux et votent pour le meilleur.',
            self::ChristmasLyve => 'La soirée de Noël, déjà réglée : les slogans des équipes, Pong-œuf, Car-ton palet et la Bataille des ballons, puis le vote du slogan et quatre titres.',
        };
    }
}
