<?php

declare(strict_types=1);

namespace App\Module\Core\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Ce que le mur doit montrer vient de changer (MVP-18).
 *
 * Deux causes, et une seule conséquence. Le commissaire choisit une vue depuis
 * son desk ; ou la partie bouge sous le mur — un tour publié, une manche
 * saisie, un classement recalculé — et la vue projetée, quelle qu'elle soit,
 * n'est plus à jour.
 *
 * L'évènement existe pour que la diffusion reste un **effet de bord d'un
 * évènement de domaine** (doc/01-architecture.md §4.2), et pour que le
 * publieur de Core n'écoute que les évènements de Core
 * (doc/07-temps-reel.md §3). Ce qui traduit les faits de Duels en ce fait-ci,
 * c'est un `EventListener`, comme Betting le fait déjà de `DuelStarted`.
 */
final readonly class MasterScreenChanged
{
    public function __construct(
        public Uuid $eventId,
    ) {
    }
}
