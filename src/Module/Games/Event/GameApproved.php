<?php

declare(strict_types=1);

namespace App\Module\Games\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un jeu est retenu au catalogue (doc/01-architecture.md §3.4).
 *
 * Le parrain voyage avec, parce que c'est lui que Betting crédite et que
 * Betting n'a pas à connaître le catalogue. Il est nul quand le jeu vient de
 * l'organisateur : il entre au catalogue sans personne à payer
 * (doc/02-base-de-donnees.md §7).
 */
final readonly class GameApproved
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $gameId,
        public string $gameName,
        public ?Uuid $sponsorId,
    ) {
    }
}
