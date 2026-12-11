<?php

declare(strict_types=1);

namespace App\Module\Teams\Contract;

use App\Module\Core\Entity\Event;

/**
 * Le match que Teams propose au mur (MVP-22, doc/01-architecture.md §3.4).
 *
 * Le pendant de `Duels\Contract\ProjectedDuelReaderInterface`, à une chose
 * près : le commissaire n'a pas de match à épingler. Quinze duels se jouent en
 * même temps, un seul match d'équipe (doc/12-glossaire.md) — l'élection n'a
 * donc pas d'arbitrage à recevoir de la section L'écran.
 *
 * Ça ne dit rien de la **durée** pendant laquelle la salle reste sur l'un
 * d'eux : le greffier, lui, accroche le mur au verdict qu'il vient de
 * confirmer, et le relâche par « Match suivant » (ADR-030). La règle
 * d'élection lit cette accroche sur la partie, et la signature ne bouge pas.
 */
interface ProjectedTeamMatchReaderInterface
{
    /** `null` quand aucun match n'est projetable. */
    public function projected(Event $event): ?ProjectedTeamMatch;

    /**
     * La bataille qui tient le mur (#278) : celle à laquelle il est accroché,
     * sinon celle qui attend son survivant quand aucun match n'est à jouer.
     */
    public function battle(Event $event): ?ProjectedTeamBattle;
}
