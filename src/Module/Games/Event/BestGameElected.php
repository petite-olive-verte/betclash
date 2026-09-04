<?php

declare(strict_types=1);

namespace App\Module\Games\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Un scrutin a rendu son verdict (doc/01-architecture.md §3.4,
 * doc/03-flow-partie.md §7).
 *
 * Le parrain voyage avec, parce que c'est lui que Betting paie et que Betting
 * n'a pas à connaître le catalogue. Il est nul quand le jeu élu est celui de
 * l'organisateur : il y a bien un vainqueur, mais personne à créditer.
 *
 * `points` est le total 3·2·1 du vainqueur, pour que l'écran maître puisse
 * l'annoncer sans redemander le dépouillement.
 */
final readonly class BestGameElected
{
    public function __construct(
        public Uuid $eventId,
        public Uuid $phaseId,
        public Uuid $gameId,
        public string $gameName,
        public ?Uuid $sponsorId,
        public int $points,
    ) {
    }
}
