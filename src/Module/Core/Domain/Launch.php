<?php

declare(strict_types=1);

namespace App\Module\Core\Domain;

/**
 * Ce que l'état de la partie interdit tant qu'elle n'est pas lancée
 * (MVP-19b, #96, doc/03-flow-partie.md §1).
 *
 * Lancer la partie, c'est ce qui ouvre tout ce qui touche aux points et aux
 * jetons. Le 26 septembre 2026, faute de cette règle, une partie entière s'est
 * jouée sur un évènement resté `open` : deux tours publiés, un duel réglé,
 * quatre mises posées.
 *
 * La règle vit ici, une fois, parce que trois modules la posent — Duels avant
 * de composer un tour, Teams avant de composer un tour d'équipes, et le desk avant
 * d'afficher un formulaire. Le **geste**, lui, appartient à l'appelant : ce qui
 * change d'un desk à l'autre n'est pas la règle, c'est ce qu'on allait faire.
 *
 * Deux phrasés, sur le modèle de `GameRefused::catalogueClosed()` (ADR-017) :
 * une partie `open` se corrige d'un bouton, et on dit lequel ; une partie finie
 * ou archivée ne se corrige plus, et on nomme son état plutôt que de renvoyer
 * vers un bouton qui n'existe plus.
 *
 * Le message est écrit pour le **desk**. Le refus opposé au parieur est ailleurs
 * — `BetRefused::bettingUnavailable()` — parce qu'un joueur ne lance pas la
 * partie et que « lance-la depuis la direction » ne lui dirait rien.
 */
final class Launch
{
    /**
     * La partie peut-elle encore être lancée ?
     *
     * La même distinction que `obstacle()` fait entre ses deux phrasés —
     * corrigible d'un bouton, ou terminé — mais rendue en booléen, pour que
     * l'écran décide d'afficher le chemin de sortie sans rejuger l'état de son
     * côté.
     */
    public static function launchable(EventStatus $status): bool
    {
        return EventStatus::Open === $status;
    }

    /**
     * @param string $gesture ce que le desk allait faire, à l'infinitif
     *                        précédé de « de » : « de générer un tour »
     */
    public static function obstacle(EventStatus $status, string $gesture): ?string
    {
        return match ($status) {
            EventStatus::Running => null,
            EventStatus::Open => \sprintf('La partie n\'est pas lancée : lance-la depuis la direction avant %s.', $gesture),
            // Un état dont on ne revient pas : on le nomme, plutôt que de
            // renvoyer vers un bouton qui n'a plus d'objet.
            default => \sprintf('Une partie %s ne permet pas %s.', $status->label(), $gesture),
        };
    }
}
