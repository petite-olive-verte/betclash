<?php

declare(strict_types=1);

namespace App\Module\Teams\Domain;

/**
 * Qui mène chaque équipe, proposé au commissaire (MVP-20).
 *
 * « Capitaines pré-remplis depuis le classement » : le classement individuel
 * donne l'**ordre**, la liste des joueurs composables donne la **population**.
 * Les deux sont nécessaires — le classement retient les forfaits (un joueur
 * parti garde ses points et son historique) et ne connaît pas les
 * spectateurs, qui n'y ont jamais joué.
 *
 * On ne repêche **pas** un joueur absent du classement pour boucher un trou :
 * le ticket dit « pré-remplis *depuis le classement* », et le commissaire a
 * de toute façon le dernier mot sur chaque case.
 *
 * Le calcul vit en domaine pur parce qu'il n'a besoin d'aucune base : deux
 * listes d'identifiants et un nombre de slots suffisent.
 */
final class CaptainProposal
{
    private function __construct()
    {
    }

    /**
     * @param list<string> $ranked   les classés, du premier au dernier
     * @param list<string> $eligible qui peut mener une équipe
     *
     * @return list<?string> une case par équipe, vide là où le classement
     *                       s'épuise
     */
    public static function of(array $ranked, array $eligible, int $teams): array
    {
        $allowed = \array_flip($eligible);
        $captains = [];

        foreach ($ranked as $id) {
            if (\count($captains) === $teams) {
                break;
            }

            if (isset($allowed[$id])) {
                $captains[] = $id;
            }
        }

        // Toujours autant de cases que d'équipes à mener : l'écran en pose
        // une par équipe, et une liste courte l'obligerait à deviner laquelle
        // manque. Un classement trop maigre laisse donc des trous, que le
        // commissaire remplit lui-même.
        return \array_pad($captains, $teams, null);
    }
}
