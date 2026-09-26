<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;

/**
 * Ce que le catalogue offre en terrains, face à ce qu'un tour demandera
 * (MVP-23b, #98).
 *
 * `doc/08-appariement-suisse.md` §4 voulait cette vérification « au lancement,
 * dans la check-list » : au moins `rounds` jeux `approved` de format duel ou
 * both, et `Σ capacités ≥ ⌊n/2⌋`. `Event::start()` y a délibérément renoncé —
 * son docblock délègue le prérequis à l'appariement, « qui refuse avec un
 * message lisible au moment où ça compte ». Ce service ne remet pas ce refus en
 * cause : il ne fait que **montrer les trois nombres** au desk, avant le
 * lancement, où le commissaire peut encore ajouter un jeu.
 *
 * Il vit dans un service et non dans le contrôleur parce que c'est une règle et
 * non une mise en forme (doc/01-architecture.md §3.3), et dans Games plutôt que
 * dans Duels parce qu'il ne lit que le catalogue : Duels garde l'arithmétique
 * qui **refuse**, celle de `SwissPairing`.
 */
final readonly class CatalogueCapacity
{
    public function __construct(
        private GameRepository $games,
        private ParticipantRepository $participants,
    ) {
    }

    public function of(Event $event): CatalogueReading
    {
        $duelGames = \array_filter(
            $this->games->catalogue($event),
            static fn (Game $game): bool => $game->getFormat()->fitsDuel(),
        );

        // Les joueurs, et non le lobby : un spectateur parie et vote, il ne
        // prend pas de terrain. C'est la même population que celle dont
        // l'appariement tire ses duels, donc la phrase se referme.
        $players = \count($this->participants->players($event));

        return new CatalogueReading(
            \count($duelGames),
            \array_sum(\array_map(static fn (Game $game): int => $game->getTables(), $duelGames)),
            $players,
            \intdiv($players, 2),
        );
    }
}
