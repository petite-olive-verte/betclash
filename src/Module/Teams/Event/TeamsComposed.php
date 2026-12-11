<?php

declare(strict_types=1);

namespace App\Module\Teams\Event;

use Symfony\Component\Uid\Uuid;

/**
 * La composition des équipes a bougé (MVP-20) : elles viennent d'être formées,
 * ou un joueur vient de changer de colonne.
 *
 * Teams dit **son** fait, et ignore qu'un mur existe. C'est
 * `Core\EventListener\OnRoomMoved` qui le redit dans le vocabulaire de Core,
 * pour que le publieur du mur n'écoute que des évènements de Core
 * (doc/07-temps-reel.md §3) — la même chaîne que pour un tour publié ou une
 * manche saisie.
 */
final readonly class TeamsComposed
{
    /**
     * @param list<string> $moved les joueurs dont l'équipe, ou le nom de
     *                            l'équipe, vient de changer (#295)
     */
    public function __construct(
        public Uuid $eventId,
        public array $moved = [],
    ) {
    }
}
