<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use App\Module\Core\Entity\Event;

/**
 * Ce que Games laisse lire du vote du meilleur jeu : les jeux en lice pendant
 * le scrutin, le jeu élu après (doc/03-flow-partie.md §7).
 *
 * Le mur le lit pour sa vue « vote », le téléphone pour sa page de vote. Le
 * vainqueur n'est nulle part en base : il se recompte depuis les bulletins,
 * comme au dépouillement, et c'est le même calcul qui paie le parrain.
 */
interface BestGameReaderInterface
{
    /**
     * Le scrutin ouvert, sinon le dernier dépouillé, sinon rien — une partie
     * qui n'a pas encore voté n'a rien à montrer.
     */
    public function ballot(Event $event): ?BestGameBallot;
}
